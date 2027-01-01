<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Security\Throttle\AuthThrottle;
use App\Security\Throttle\LoginThrottleSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/** D-199 (BL-005) — limitation des tentatives de connexion, à travers les vraies routes et la vraie base. */
final class AuthThrottleTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const PASSWORD = 'Limite199!ok';
    private const HOME = '203.0.113.10';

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
            $c->executeStatement('DELETE r FROM refresh_tokens r JOIN user u ON u.email = r.username WHERE u.id = ?', [$id]);
            $c->executeStatement('DELETE FROM user WHERE id = ?', [$id]);
        }
        parent::tearDown();
    }

    public function test_repeated_failures_are_slowed_down_progressively_and_never_locked_for_good(): void
    {
        $email = $this->user()->getEmail();
        for ($i = 1; $i <= 5; ++$i) {
            self::assertSame(401, $this->login($email, 'faux')->getStatusCode(), "essai $i");
        }
        // Le 5e échec ouvre l'attente : même le bon mot de passe attend, avec un message exploitable.
        $refused = $this->login($email, self::PASSWORD);
        self::assertSame(429, $refused->getStatusCode());
        self::assertSame('30', $refused->headers->get('Retry-After'));
        self::assertSame(['code' => 'TOO_MANY_ATTEMPTS', 'message' => 'Trop de tentatives. Réessayez dans 30 secondes.', 'retryAfter' => 30], $this->body($refused));

        // Insister pendant l'attente ne la prolonge pas.
        $this->time->sleep(20);
        self::assertSame('10', $this->login($email, 'faux')->headers->get('Retry-After'));
        $this->time->sleep(10);

        $waits = [];
        for ($i = 0; $i < 6; ++$i) {
            self::assertSame(401, $this->login($email, 'faux')->getStatusCode());
            $waits[] = (int) $this->login($email, 'faux')->headers->get('Retry-After');
            $this->time->sleep(end($waits));
        }
        self::assertSame([60, 120, 300, 900, 900, 900], $waits, 'progressive et plafonnée');

        self::assertSame(200, $this->login($email, self::PASSWORD)->getStatusCode(), 'jamais bloqué définitivement');
        self::assertSame(401, $this->login($email, 'faux')->getStatusCode(), 'la réussite a remis le compteur à zéro');
    }

    public function test_an_unknown_account_gets_exactly_the_same_answers(): void
    {
        $known = $this->user()->getEmail();
        $pending = $this->user(password: null)->getEmail();
        $unknown = 'inconnu-' . bin2hex(random_bytes(4)) . '@surgicalhub.test';
        $answers = [];
        foreach ([$known, $unknown, $pending] as $n => $email) {
            for ($i = 0; $i < 6; ++$i) {
                $r = $this->login($email, 'faux', "198.51.100.$n");
                $answers[$n][] = [$r->getStatusCode(), $r->getContent(), $r->headers->get('Retry-After')];
            }
        }
        self::assertSame($answers[0], $answers[1]);
        self::assertSame($answers[0], $answers[2]);
    }

    public function test_an_account_that_cannot_be_checked_costs_a_password_hash_like_the_others(): void
    {
        $event = function (?User $user): LoginFailureEvent {
            $badge = new UserBadge('x@surgicalhub.test', static fn () => $user ?? throw new UserNotFoundException());

            return new LoginFailureEvent(new BadCredentialsException(), $this->createMock(AuthenticatorInterface::class), new Request(), null, 'login', new Passport($badge, new PasswordCredentials('faux')));
        };
        foreach ([[null, 1], [$this->user(password: null), 1], [$this->user(), 0]] as [$user, $hashes]) {
            $hasher = $this->createMock(PasswordHasherInterface::class);
            $hasher->expects(self::exactly($hashes))->method('hash')->willReturn('h');
            $factory = $this->createMock(PasswordHasherFactoryInterface::class);
            $factory->method('getPasswordHasher')->willReturn($hasher);
            (new LoginThrottleSubscriber(static::getContainer()->get(AuthThrottle::class), new RequestStack(), $factory))->onFailure($event($user));
        }
    }

    public function test_a_distributed_attack_slows_the_account_down_but_not_its_known_device(): void
    {
        $email = $this->user()->getEmail();
        $device = $this->body($this->login($email, self::PASSWORD))['device_token'];

        for ($i = 1; $i <= 20; ++$i) {
            self::assertSame(401, $this->login($email, 'faux', "198.51.100.$i")->getStatusCode(), "adresse $i");
        }
        self::assertSame(429, $this->login($email, 'faux', '198.51.100.99')->getStatusCode(), 'une adresse neuve est freinée elle aussi');
        self::assertSame(429, $this->login($email, self::PASSWORD, '192.0.2.5')->getStatusCode(), 'appareil inconnu');
        self::assertSame(200, $this->login($email, self::PASSWORD, '192.0.2.5', [$device])->getStatusCode(), 'un tiers ne peut pas bloquer la personne sur son appareil');

        // Un appareil connu n'ouvre pas une porte : il a son propre compteur.
        for ($i = 1; $i <= 5; ++$i) {
            self::assertSame(401, $this->login($email, 'faux', "192.0.2.$i", [$device])->getStatusCode());
        }
        self::assertSame(429, $this->login($email, 'faux', '192.0.2.77', [$device])->getStatusCode());
    }

    public function test_a_device_token_is_bound_to_its_account_and_cannot_be_forged(): void
    {
        $mine = $this->user()->getEmail();
        $victim = $this->user()->getEmail();
        $token = $this->body($this->login($mine, self::PASSWORD))['device_token'];
        $expired = static::getContainer()->get(AuthThrottle::class)->issueDeviceToken($victim, new \DateTimeImmutable('2020-01-01'));
        for ($i = 1; $i <= 5; ++$i) {
            $this->login($victim, 'faux');
        }
        foreach ([$token, $expired, strrev($token), 'x', ['a'], null] as $bad) {
            self::assertSame(429, $this->login($victim, self::PASSWORD, self::HOME, [$bad])->getStatusCode());
        }
    }

    public function test_one_address_trying_many_accounts_is_slowed_down(): void
    {
        for ($i = 1; $i <= 40; ++$i) {
            self::assertSame(401, $this->login("cible$i@surgicalhub.test", 'Printemps2027')->getStatusCode());
        }
        $user = $this->user()->getEmail();
        self::assertSame(429, $this->login($user, self::PASSWORD)->getStatusCode());
        self::assertSame(200, $this->login($user, self::PASSWORD, '203.0.113.11')->getStatusCode(), 'une autre adresse n\'est pas touchée');
    }

    public function test_only_the_proxy_address_is_trusted_and_an_ipv6_network_counts_as_one(): void
    {
        $email = $this->user()->getEmail();
        for ($i = 1; $i <= 5; ++$i) {
            $this->login($email, 'faux', "2001:db8:1:2::$i");
        }
        self::assertSame(429, $this->login($email, 'faux', '2001:db8:1:2:ffff::1')->getStatusCode());
        self::assertSame(401, $this->login($email, 'faux', '2001:db8:1:3::1')->getStatusCode());

        // Une adresse joignant PHP directement depuis Internet ne choisit pas la sienne.
        for ($i = 1; $i <= 5; ++$i) {
            $last = $this->login($email, 'faux', "192.0.2.$i", [], '8.8.8.8');
        }
        self::assertSame(401, $last->getStatusCode());
        self::assertSame(429, $this->login($email, 'faux', '192.0.2.200', [], '8.8.8.8')->getStatusCode());
    }

    public function test_suspended_account_keeps_its_message_and_is_not_counted_as_a_failure(): void
    {
        $email = $this->user(active: false)->getEmail();
        for ($i = 0; $i < 8; ++$i) {
            $r = $this->login($email, self::PASSWORD);
            self::assertSame(401, $r->getStatusCode());
            self::assertSame('ACCOUNT_SUSPENDED', $this->body($r)['code']);
        }
    }

    public function test_invalid_tokens_are_counted_but_a_valid_session_is_never_refused(): void
    {
        $email = $this->user()->getEmail();
        $session = $this->body($this->login($email, self::PASSWORD));
        $codes = [];
        for ($i = 0; $i < 61; ++$i) {
            $this->client->request('GET', '/api/invitations/' . bin2hex(random_bytes(32)), server: $this->from(self::HOME));
            $codes[] = $this->client->getResponse()->getStatusCode();
        }
        self::assertSame(200, $codes[59]);
        self::assertSame(429, $codes[60]);

        $refresh = fn (string $token) => $this->json('/api/auth/refresh', ['refresh_token' => $token], self::HOME);
        self::assertSame(401, $refresh('faux')->getStatusCode(), 'une session expirée mène toujours à la connexion');
        $ok = $refresh($session['refresh_token']);
        self::assertSame(200, $ok->getStatusCode(), 'même adresse, session valide');
        self::assertArrayHasKey('device_token', $this->body($ok));
    }

    public function test_parallel_attempts_cannot_slip_through_together(): void
    {
        $code = '$_SERVER["APP_ENV"]="test"; require "vendor/autoload.php"; (new Symfony\Component\Dotenv\Dotenv())->bootEnv(".env"); $k=new App\Kernel("test",false); $k->boot();'
            . '$s=new App\Security\Throttle\AuthThrottleStore($k->getContainer()->get("doctrine")->getConnection(), new Symfony\Component\Clock\NativeClock()); while (microtime(true) < (float) $argv[1]) { usleep(500); }'
            . 'for ($i=0;$i<5;$i++) echo $s->attempt(App\Security\Throttle\ThrottleRule::PAIR, "pair:parallele")["retryAfter"] === 0 ? "1" : "0";';
        $start = (string) (microtime(true) + 6);
        $jobs = array_map(static fn () => new Process([PHP_BINARY, '-r', $code, '--', $start], dirname(__DIR__, 2)), range(1, 6));
        array_walk($jobs, static fn (Process $p) => $p->setTimeout(60)->start());
        $accepted = 0;
        foreach ($jobs as $p) {
            self::assertSame(0, $p->wait(), $p->getErrorOutput());
            self::assertMatchesRegularExpression('/^[01]{5}$/', trim($p->getOutput()));
            $accepted += substr_count($p->getOutput(), '1');
        }
        self::assertSame(5, $accepted, '30 demandes simultanées, 5 essais accordés');
    }

    public function test_nothing_personal_is_stored_and_support_can_lift_an_account_wait(): void
    {
        $email = $this->user()->getEmail();
        for ($i = 1; $i <= 20; ++$i) {
            $this->login($email, 'faux', "198.51.100.$i");
        }
        $stored = json_encode($this->em->getConnection()->fetchAllAssociative('SELECT * FROM auth_throttle'));
        self::assertStringNotContainsString(strtok($email, '@'), $stored);
        self::assertStringNotContainsString('198.51.100', $stored);
        self::assertSame(429, $this->login($email, self::PASSWORD, '192.0.2.5')->getStatusCode());
        self::assertTrue(static::getContainer()->get(AuthThrottle::class)->unlock(strtoupper($email)));
        self::assertSame(200, $this->login($email, self::PASSWORD, '192.0.2.5')->getStatusCode());
    }

    public function test_blocked_attempts_are_logged_without_any_secret_then_capped_and_an_alert_is_raised(): void
    {
        $log = new TestHandler();
        static::getContainer()->get('monolog.logger.auth')->pushHandler($log);
        $opens = function (int $n): void {
            $email = "cible$n@surgicalhub.test";
            for ($i = 1; $i <= 6; ++$i) {
                $this->login($email, 'MotDePasseTape', "198.51.100.$n");
            }
        };
        $waits = fn (int $n) => $this->em->getConnection()->executeStatement("UPDATE auth_throttle SET attempts = ? WHERE bucket LIKE 'waits:%'", [$n]);
        $events = static fn () => array_map(static fn ($r) => $r->context['event'], $log->getRecords());

        $opens(1);
        self::assertSame(['auth.throttled'], $events(), 'une ligne par attente ouverte, aucune par tentative refusée');
        self::assertSame('198.51.100.1', $log->getRecords()[0]->context['address']);

        $waits(19);
        $opens(2);
        self::assertSame(['auth.throttled', 'auth.throttled', 'auth.attack_suspected'], $events());
        self::assertSame(400, $log->getRecords()[2]->level->value, 'niveau erreur : transmis à la surveillance');

        $waits(99);
        $opens(3);
        $opens(4);
        $opens(5);
        self::assertCount(4, $events(), 'plus aucun détail après 100 attentes dans l\'heure');
        $waits(199);
        $opens(6);
        self::assertSame('auth.attack_suspected', $events()[4], 'l\'ampleur reste signalée');

        $written = json_encode(array_map(static fn ($r) => $r->toArray(), $log->getRecords()));
        foreach (['MotDePasseTape', 'cible', 'surgicalhub.test'] as $secret) {
            self::assertStringNotContainsString($secret, $written);
        }

        $this->time->sleep(3600);
        $opens(7);
        self::assertSame('auth.throttled', $events()[5], 'le compte repart à l\'heure suivante');
    }

    // ── Outils ────────────────────────────────────────────────────────────

    private function user(bool $active = true, ?string $password = self::PASSWORD): User
    {
        $u = (new User())->setEmail('bl005-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles(['ROLE_MANAGER'])->setActive($active);
        if ($password !== null) {
            $u->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($u, $password));
        }
        $this->em->persist($u);
        $this->em->flush();
        $this->users[] = (int) $u->getId();

        return $u;
    }

    /** @param array<mixed> $devices */
    private function login(string $email, string $password, string $ip = self::HOME, array $devices = [], string $peer = '172.18.0.9'): Response
    {
        return $this->json('/api/auth/login', ['email' => $email, 'password' => $password, 'deviceTokens' => $devices], $ip, $peer);
    }

    /** @param array<string, mixed> $body */
    private function json(string $url, array $body, string $ip, string $peer = '172.18.0.9'): Response
    {
        $this->client->request('POST', $url, server: $this->from($ip, $peer) + ['CONTENT_TYPE' => 'application/json'], content: json_encode($body));

        return $this->client->getResponse();
    }

    /** @return array<string, string> ce que nginx transmet : l'adresse de Traefik, et celle du client dans l'en-tête */
    private function from(string $ip, string $peer = '172.18.0.9'): array
    {
        return ['REMOTE_ADDR' => $peer, 'HTTP_X_FORWARDED_FOR' => $ip];
    }

    /** @return array<string, mixed> */
    private function body(Response $r): array
    {
        return json_decode((string) $r->getContent(), true) ?? [];
    }
}
