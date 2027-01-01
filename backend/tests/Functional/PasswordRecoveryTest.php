<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Security\Password\PasswordService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** D-200 (BL-115) — mot de passe oublié et changement de mot de passe, par les vraies routes et la vraie base. */
final class PasswordRecoveryTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const OLD = 'Ancien115!ok';
    private const NEW = 'Nouveau115!ok';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private \Symfony\Component\Clock\ClockInterface $time;
    /** @var list<int> */
    private array $users = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->executeStatement('DELETE FROM auth_throttle');
        $this->time = static::mockTime('2027-01-04 08:00:00');
    }

    protected function tearDown(): void
    {
        $c = $this->em->getConnection();
        $c->executeStatement('DELETE FROM auth_throttle');
        foreach ($this->users as $id) {
            $c->executeStatement('DELETE FROM outbound_notification WHERE recipient_user_id = ?', [$id]);
            $c->executeStatement('DELETE r FROM refresh_tokens r JOIN user u ON u.email = r.username WHERE u.id = ?', [$id]);
            $c->executeStatement('DELETE FROM user WHERE id = ?', [$id]);
        }
        parent::tearDown();
    }

    public function test_the_answer_is_the_same_whether_the_account_exists_or_not(): void
    {
        $known = $this->post('/api/auth/password/forgot', ['email' => $this->user()->getEmail()]);
        $unknown = $this->post('/api/auth/password/forgot', ['email' => 'personne-' . uniqid() . '@surgicalhub.test']);
        self::assertSame(202, $known->getStatusCode(), (string) $known->getContent());
        self::assertSame([$known->getStatusCode(), $known->getContent()], [$unknown->getStatusCode(), $unknown->getContent()]);
        self::assertSame(422, $this->post('/api/auth/password/forgot', ['email' => 'pas une adresse'])->getStatusCode());
    }

    public function test_the_link_changes_the_password_once_and_closes_every_session(): void
    {
        $user = $this->user();
        $session = $this->body($this->login($user, self::OLD));
        $token = $this->link($user);
        $other = $this->link($user);

        self::assertSame(422, $this->reset($token, 'court')->getStatusCode(), 'une saisie refusée ne consomme pas le lien');
        self::assertSame(200, $this->reset($token, self::NEW)->getStatusCode());
        self::assertSame(422, $this->reset($token, 'Autre115!ok')->getStatusCode(), 'le lien ne sert qu\'une fois');
        self::assertSame(422, $this->reset($other, 'Autre115!ok')->getStatusCode(), 'les autres liens tombent aussi');

        self::assertSame(401, $this->post('/api/auth/refresh', ['refresh_token' => $session['refresh_token']])->getStatusCode());
        self::assertSame(401, $this->get('/api/me', $session['token'])->getStatusCode());
        self::assertSame(401, $this->login($user, self::OLD)->getStatusCode());
        self::assertSame(200, $this->login($user, self::NEW)->getStatusCode());
        self::assertSame(['PASSWORD_RESET', 'PASSWORD_RESET', 'PASSWORD_CHANGED'], $this->sent($user), 'la personne est prévenue du changement');
    }

    public function test_an_expired_or_altered_link_is_refused(): void
    {
        $user = $this->user();
        $token = $this->link($user);
        [$id, $expires, $signature] = explode('.', $token);
        self::assertSame(422, $this->reset("$id." . ((int) $expires + 60) . ".$signature", self::NEW)->getStatusCode(), 'durée falsifiée');
        self::assertSame(422, $this->reset($this->user()->getId() . ".$expires.$signature", self::NEW)->getStatusCode(), 'autre compte');
        $this->time->sleep(PasswordService::LINK_TTL);
        self::assertSame(422, $this->reset($token, self::NEW)->getStatusCode(), 'expiré');
        self::assertSame(200, $this->login($user, self::OLD)->getStatusCode(), 'rien n\'a changé');
    }

    public function test_nothing_is_sent_to_a_suspended_or_not_yet_activated_account(): void
    {
        foreach ([$this->user(active: false), $this->user(activated: false)] as $user) {
            static::getContainer()->get(PasswordService::class)->sendLink((string) $user->getEmail());
            self::assertSame([], $this->sent($user));
        }
        $user = $this->user();
        $token = $this->link($user);
        $this->em->getConnection()->executeStatement('UPDATE user SET active = 0 WHERE id = ?', [$user->getId()]);
        self::assertSame(422, $this->reset($token, self::NEW)->getStatusCode(), 'suspendu entre-temps');
    }

    public function test_a_mailbox_is_never_flooded_and_the_answer_does_not_tell(): void
    {
        $user = $this->user();
        $transport = static::getContainer()->get('messenger.transport.async');
        $sent = 0;
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(202, $this->post('/api/auth/password/forgot', ['email' => $user->getEmail()])->getStatusCode());
            $sent += count(array_filter($transport->getSent(), static fn ($e) => $e->getMessage() instanceof \App\Message\PasswordLinkRequestedMessage));
            $transport->reset();
        }
        self::assertSame(3, $sent);
    }

    public function test_changing_it_from_the_profile_keeps_this_device_and_closes_the_others(): void
    {
        $user = $this->user();
        $here = $this->body($this->login($user, self::OLD));
        $elsewhere = $this->body($this->login($user, self::OLD));

        $wrong = $this->change($here['token'], 'faux', self::NEW);
        self::assertSame(422, $wrong->getStatusCode());
        self::assertSame(['error' => ['code' => 'PASSWORD_REFUSED', 'message' => "Le mot de passe actuel n'est pas correct."]], $this->body($wrong));

        $ok = $this->change($here['token'], self::OLD, self::NEW);
        self::assertSame(200, $ok->getStatusCode(), (string) $ok->getContent());
        self::assertSame(200, $this->get('/api/me', $this->body($ok)['token'])->getStatusCode());
        self::assertSame(401, $this->get('/api/me', $elsewhere['token'])->getStatusCode());
        self::assertSame(200, $this->login($user, self::NEW)->getStatusCode());
        self::assertSame(['PASSWORD_CHANGED'], $this->sent($user));
    }

    public function test_guessing_the_current_password_from_an_open_session_is_slowed_down(): void
    {
        $user = $this->user();
        $token = $this->body($this->login($user, self::OLD))['token'];
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(422, $this->change($token, "faux$i", self::NEW)->getStatusCode());
        }
        self::assertSame(429, $this->change($token, self::OLD, self::NEW)->getStatusCode());
        self::assertSame(401, $this->post('/api/me/password', ['currentPassword' => self::OLD, 'password' => self::NEW])->getStatusCode(), 'sans session');
    }

    private function user(bool $active = true, bool $activated = true): User
    {
        $user = (new User())->setEmail('mdp-' . uniqid() . '@surgicalhub.test')->setRoles(['ROLE_INSTRUMENTIST'])->setFirstname('Mot')->setLastname('Depasse')->setActive($active);
        $user->setPassword($activated ? static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::OLD) : null);
        $this->em->persist($user);
        $this->em->flush();
        $this->users[] = (int) $user->getId();

        return $user;
    }

    /** Le lien tel qu'il part dans l'e-mail ; il n'est gardé dans aucun journal. */
    private function link(User $user): string
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        $transport->reset();
        static::getContainer()->get(PasswordService::class)->sendLink((string) $user->getEmail());
        $message = $transport->getSent()[0]->getMessage();
        self::assertFalse($message->storeRenderedBody);
        $token = explode('#', $message->context['url'])[1];
        $journal = $this->em->getConnection()->fetchAssociative('SELECT * FROM outbound_notification WHERE recipient_user_id = ? ORDER BY id DESC LIMIT 1', [$user->getId()]);
        self::assertStringNotContainsString($token, json_encode($journal));

        return $token;
    }

    /** @return list<string> */
    private function sent(User $user): array
    {
        return $this->em->getConnection()->fetchFirstColumn('SELECT notification_type FROM outbound_notification WHERE recipient_user_id = ? ORDER BY id', [$user->getId()]);
    }

    private function login(User $user, string $password): Response
    {
        return $this->post('/api/auth/login', ['email' => $user->getEmail(), 'password' => $password]);
    }

    private function reset(string $token, string $password): Response
    {
        return $this->post('/api/auth/password/reset', ['token' => $token, 'password' => $password]);
    }

    private function change(string $jwt, string $current, string $new): Response
    {
        return $this->post('/api/me/password', ['currentPassword' => $current, 'password' => $new], $jwt);
    }

    private function post(string $url, array $body, ?string $jwt = null): Response
    {
        $this->client->request('POST', $url, server: ['CONTENT_TYPE' => 'application/json'] + ($jwt ? ['HTTP_AUTHORIZATION' => "Bearer $jwt"] : []), content: json_encode($body));

        return $this->client->getResponse();
    }

    private function get(string $url, string $jwt): Response
    {
        $this->client->request('GET', $url, server: ['HTTP_AUTHORIZATION' => "Bearer $jwt"]);

        return $this->client->getResponse();
    }

    private function body(Response $response): array
    {
        return json_decode((string) $response->getContent(), true);
    }
}
