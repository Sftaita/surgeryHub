<?php

namespace App\Tests\Functional;

use App\Entity\Firm;
use App\Entity\Hospital;
use App\Entity\InterventionType;
use App\Entity\MaterialItem;
use App\Entity\MaterialLine;
use App\Entity\Mission;
use App\Entity\MissionExecution;
use App\Entity\User;
use App\Entity\NotificationDispatch;
use App\Enum\MissionStatus;
use App\Enum\NotificationType;
use App\Message\SurgeonEncodingChangedMessage;
use App\MessageHandler\SurgeonEncodingChangedMessageHandler;
use App\Enum\MissionType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * BL-142 (phase B) — une saisie renvoyée après une coupure n'est enregistrée qu'une fois ; des heures modifiées ailleurs ne sont
 * jamais écrasées ; un encodage dont une saisie manque n'est jamais soumis. Sans les nouveaux en-têtes, rien ne change.
 */
final class EncodingOperationReplayTest extends WebTestCase
{
    private const PASSWORD = 'Encodage154!';

    private EntityManagerInterface $em;
    private array $created = ['missions' => [], 'users' => [], 'sites' => [], 'firms' => [], 'items' => [], 'types' => []];

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        if (isset($this->em) && $this->em->isOpen()) {
            $c = $this->em->getConnection();
            $missions = implode(',', array_map('intval', $this->created['missions'])) ?: '0';
            $users = implode(',', array_map('intval', $this->created['users'])) ?: '0';
            $c->executeStatement("DELETE FROM notification_dispatch WHERE recipient_user_id IN ($users) OR mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM notification_event WHERE user_id IN ($users) OR mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM outbound_notification WHERE recipient_user_id IN ($users) OR mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM mission_encoding_comment WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM audit_event WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM client_operation WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM material_line WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM mission_intervention WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM mission_execution WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM mission_assignment WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM mission WHERE id IN ($missions)");
            foreach ($this->created['items'] as $id) { $c->executeStatement('DELETE FROM material_item WHERE id = ?', [$id]); }
            foreach ($this->created['types'] as $id) { $c->executeStatement('DELETE FROM intervention_type WHERE id = ?', [$id]); }
            foreach ($this->created['firms'] as $id) { $c->executeStatement('DELETE FROM firm WHERE id = ?', [$id]); }
            $c->executeStatement("DELETE FROM refresh_tokens WHERE username IN (SELECT email FROM user WHERE id IN ($users))");
            $c->executeStatement("DELETE FROM user WHERE id IN ($users)");
            foreach ($this->created['sites'] as $id) { $c->executeStatement('DELETE FROM hospital WHERE id = ?', [$id]); }
        }
        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function boot(): KernelBrowser
    {
        $client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        return $client;
    }

    private function user(string $role, string $firstname): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $u = (new User())
            ->setEmail('bl142-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')
            ->setRoles([$role])
            ->setActive(true)
            ->setFirstname($firstname)
            ->setLastname('BL142');
        $u->setPassword($hasher->hashPassword($u, self::PASSWORD));
        $this->em->persist($u);
        $this->em->flush();
        $this->created['users'][] = $u->getId();
        return $u;
    }

    private function login(KernelBrowser $client, User $user): string
    {
        $client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $user->getEmail(), 'password' => self::PASSWORD]));
        $data = json_decode((string) $client->getResponse()->getContent(), true) ?? [];
        self::assertArrayHasKey('token', $data, (string) $client->getResponse()->getContent());
        return $data['token'];
    }

    /** @return array{Mission, User, User} mission, son chirurgien, son instrumentiste (null si sans) */
    private function mission(MissionStatus $status, bool $withInstrumentist = true, string $start = '-3 days', ?User $surgeon = null): array
    {
        $site = (new Hospital())->setName('BL142-' . bin2hex(random_bytes(3)));
        $this->em->persist($site);
        $this->em->flush();
        $this->created['sites'][] = $site->getId();

        $surgeon ??= $this->user('ROLE_SURGEON', 'Paul');
        $instr = $withInstrumentist ? $this->user('ROLE_INSTRUMENTIST', 'Diane') : null;
        $startAt = (new \DateTimeImmutable($start))->setTime(8, 0);

        $m = (new Mission())
            ->setType(MissionType::BLOCK)
            ->setSite($site)
            ->setSurgeon($surgeon)
            ->setCreatedBy($surgeon)
            ->setStartAt($startAt)
            ->setEndAt($startAt->modify('+9 hours'))
            ->setStatus($status);
        if ($instr !== null) {
            $m->setInstrumentist($instr);
        }
        if (in_array($status, [MissionStatus::VALIDATED, MissionStatus::CLOSED], true)) {
            $m->setEncodingLockedAt(new \DateTimeImmutable('-1 day'));
        }
        $this->em->persist($m);
        if ($instr !== null) {
            $execution = (new MissionExecution())->setMission($m);
            $execution->setActualStartAt($startAt);
            $execution->setActualEndAt($startAt->modify('+3 hours 30 minutes'));
            $m->setExecution($execution);
            $this->em->persist($execution);
        }
        $this->em->flush();
        $this->created['missions'][] = $m->getId();

        return [$m, $surgeon, $instr];
    }

    /** @return array{InterventionType, InterventionType, Firm, MaterialItem} */
    private function catalogue(): array
    {
        $firm = (new Firm())->setName('BL142-Firm-' . bin2hex(random_bytes(3)));
        $this->em->persist($firm);
        $types = [];
        foreach (['A', 'B'] as $suffix) {
            $t = (new InterventionType())->setCode('BL142-' . $suffix . bin2hex(random_bytes(3)))->setLabel('Arthroscopie BL142 ' . $suffix)->setActive(true);
            $this->em->persist($t);
            $types[] = $t;
        }
        $item = (new MaterialItem())->setFirm($firm)->setReferenceCode('BL142-' . bin2hex(random_bytes(3)))->setLabel('Ancre BL142')->setUnit('u');
        $this->em->persist($item);
        $this->em->flush();
        $this->created['firms'][] = $firm->getId();
        $this->created['types'][] = $types[0]->getId();
        $this->created['types'][] = $types[1]->getId();
        $this->created['items'][] = $item->getId();

        return [$types[0], $types[1], $firm, $item];
    }

    private function send(KernelBrowser $client, string $token, string $method, string $uri, ?array $body = null, ?int $ifMatch = null): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        if ($ifMatch !== null) {
            $server['HTTP_IF_MATCH'] = '"' . $ifMatch . '"';
        }
        $client->request($method, $uri, server: $server, content: $body === null ? null : json_encode($body));
        return $client->getResponse();
    }

    private function get(KernelBrowser $client, string $token, string $uri): array
    {
        $response = $this->send($client, $token, 'GET', $uri);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        return json_decode((string) $response->getContent(), true);
    }

    private function errorCode(Response $response): ?string
    {
        return json_decode((string) $response->getContent(), true)['error']['code'] ?? null;
    }

    /** @return array{int, int} id et version de la première ligne de matériel servie par GET .../encoding */
    private function firstLine(KernelBrowser $client, string $token, int $missionId): array
    {
        $line = $this->get($client, $token, "/api/missions/$missionId/encoding")['entries'][0]['materialLines'][0];
        return [$line['id'], $line['version']];
    }

    private function op(): string
    {
        return vsprintf('%s%s-%s-4%.3s-8%.3s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
    }

    /** @param array<string, string> $headers */
    private function write(KernelBrowser $client, string $token, string $method, string $uri, ?array $body, array $headers): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(strtr($name, '-', '_'))] = $value;
        }
        $client->request($method, $uri, server: $server, content: $body === null ? null : json_encode($body));

        return $client->getResponse();
    }

    private function rows(string $table, int $missionId): int
    {
        return (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne("SELECT COUNT(*) FROM $table WHERE mission_id = ?", [$missionId]);
    }

    public function test_a_resent_entry_is_recorded_once_and_returns_its_element(): void
    {
        $client = $this->boot();
        [$mission, , $nurse] = $this->mission(MissionStatus::ENCODING_IN_PROGRESS);
        [$type, , $firm, $item] = $this->catalogue();
        $id = (int) $mission->getId();
        $token = $this->login($client, $nurse);
        $body = ['interventionTypeId' => $type->getId(), 'primaryFirmId' => $firm->getId()];
        $op = ['X-Operation-Id' => $this->op()];

        $first = $this->write($client, $token, 'POST', "/api/missions/$id/interventions", $body, $op);
        self::assertSame(201, $first->getStatusCode(), (string) $first->getContent());
        $intervention = json_decode((string) $first->getContent(), true)['id'];
        for ($i = 0; $i < 3; $i++) {
            $again = $this->write($client, $token, 'POST', "/api/missions/$id/interventions", $body, $op);
            self::assertSame(200, $again->getStatusCode());
            self::assertSame(['replayed' => true, 'id' => $intervention], json_decode((string) $again->getContent(), true));
        }
        self::assertSame(1, $this->rows('mission_intervention', $id));

        // Matériel, puis suppression renvoyée alors que la ligne n'existe plus : succès, jamais « introuvable ».
        $line = json_decode((string) $this->write($client, $token, 'POST', "/api/missions/$id/material-lines", ['missionInterventionId' => $intervention, 'itemId' => $item->getId(), 'quantity' => '2'], ['X-Operation-Id' => $this->op()])->getContent(), true);
        $delete = ['X-Operation-Id' => $this->op(), 'If-Match' => '"' . $line['version'] . '"'];
        self::assertSame(204, $this->write($client, $token, 'DELETE', "/api/missions/$id/material-lines/{$line['id']}", null, $delete)->getStatusCode());
        self::assertSame(200, $this->write($client, $token, 'DELETE', "/api/missions/$id/material-lines/{$line['id']}", null, $delete)->getStatusCode());
        self::assertSame(0, $this->rows('material_line', $id));

        // Modification renvoyée avec la version d'origine : succès, jamais un faux conflit.
        $patch = ['X-Operation-Id' => $this->op(), 'If-Match' => '"' . $this->get($client, $token, "/api/missions/$id/encoding")['entries'][0]['version'] . '"'];
        self::assertSame(204, $this->write($client, $token, 'PATCH', "/api/missions/$id/interventions/$intervention", ['primaryFirmId' => null, 'withoutFirm' => true], $patch)->getStatusCode());
        self::assertSame(200, $this->write($client, $token, 'PATCH', "/api/missions/$id/interventions/$intervention", ['primaryFirmId' => null, 'withoutFirm' => true], $patch)->getStatusCode());
    }

    public function test_an_identifier_never_serves_two_requests(): void
    {
        $client = $this->boot();
        [$mission, $surgeon, $nurse] = $this->mission(MissionStatus::ENCODING_IN_PROGRESS);
        [$typeA, $typeB, $firm] = $this->catalogue();
        $id = (int) $mission->getId();
        $token = $this->login($client, $nurse);
        $other = $this->login($client, $surgeon);
        $uri = "/api/missions/$id/interventions";
        $op = ['X-Operation-Id' => $this->op()];
        $body = ['interventionTypeId' => $typeA->getId(), 'primaryFirmId' => $firm->getId()];
        self::assertSame(201, $this->write($client, $token, 'POST', $uri, $body, $op)->getStatusCode());

        $changed = $this->write($client, $token, 'POST', $uri, ['interventionTypeId' => $typeB->getId()] + $body, $op);
        self::assertSame([409, 'OPERATION_ID_REUSED'], [$changed->getStatusCode(), $this->errorCode($changed)]);
        $someoneElse = $this->write($client, $other, 'POST', $uri, $body, $op);
        self::assertSame([409, 'OPERATION_ID_REUSED'], [$someoneElse->getStatusCode(), $this->errorCode($someoneElse)]);
        self::assertSame(400, $this->write($client, $token, 'POST', $uri, $body, ['X-Operation-Id' => 'pas-un-uuid'])->getStatusCode());
        self::assertSame(1, $this->rows('mission_intervention', $id));
    }

    public function test_a_refused_entry_leaves_no_trace_and_may_be_corrected(): void
    {
        $client = $this->boot();
        [$mission, , $nurse] = $this->mission(MissionStatus::ENCODING_IN_PROGRESS);
        [$type, , $firm] = $this->catalogue();
        $id = (int) $mission->getId();
        $token = $this->login($client, $nurse);
        $refused = $this->write($client, $token, 'POST', "/api/missions/$id/interventions", ['interventionTypeId' => 999999999, 'primaryFirmId' => $firm->getId()], ['X-Operation-Id' => $this->op()]);
        self::assertGreaterThanOrEqual(400, $refused->getStatusCode());
        self::assertSame(0, $this->rows('client_operation', $id));

        // Sans en-tête (écran ouvert avant la mise à jour) : comportement inchangé, rien n'est inscrit.
        for ($i = 0; $i < 2; $i++) {
            self::assertSame(201, $this->write($client, $token, 'POST', "/api/missions/$id/interventions", ['interventionTypeId' => $type->getId(), 'primaryFirmId' => $firm->getId()], [])->getStatusCode());
        }
        self::assertSame([2, 0], [$this->rows('mission_intervention', $id), $this->rows('client_operation', $id)]);
    }

    public function test_hours_changed_elsewhere_are_never_overwritten(): void
    {
        $client = $this->boot();
        [$mission, , $nurse] = $this->mission(MissionStatus::ENCODING_IN_PROGRESS);
        $id = (int) $mission->getId();
        $token = $this->login($client, $nurse);
        $uri = "/api/missions/$id/execution";
        $hours = fn (string $end): array => ['actualStartAt' => $mission->getStartAt()->format('Y-m-d') . 'T08:00:00+02:00', 'actualEndAt' => $mission->getStartAt()->format('Y-m-d') . "T$end:00+02:00"];
        $read = $this->get($client, $token, $uri)['version'];

        // L'autre appareil enregistre d'abord ; celui-ci avait lu l'ancienne version.
        $done = $this->write($client, $token, 'PATCH', $uri, $hours('12:00'), ['If-Match' => "\"$read\"", 'X-Operation-Id' => $this->op()]);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getContent());
        $current = json_decode((string) $done->getContent(), true)['version'];
        self::assertNotSame($read, $current);
        $late = $this->write($client, $token, 'PATCH', $uri, $hours('13:00'), ['If-Match' => "\"$read\"", 'X-Operation-Id' => $this->op()]);
        self::assertSame([409, 'ENCODING_CONCURRENT_MODIFICATION'], [$late->getStatusCode(), $this->errorCode($late)]);
        self::assertSame($current, $this->get($client, $token, $uri)['version']);

        self::assertSame(200, $this->write($client, $token, 'PATCH', $uri, $hours('13:00'), ['If-Match' => "\"$current\""])->getStatusCode());
        self::assertSame(200, $this->write($client, $token, 'PATCH', $uri, $hours('14:00'), [])->getStatusCode(), 'un écran plus ancien n\'envoie pas de version');
    }

    public function test_an_encoding_with_a_missing_entry_is_never_submitted(): void
    {
        $client = $this->boot();
        [$mission, , $nurse] = $this->mission(MissionStatus::ENCODING_IN_PROGRESS);
        [$type, , $firm] = $this->catalogue();
        $id = (int) $mission->getId();
        $token = $this->login($client, $nurse);
        $sent = $this->op();
        $lost = $this->op();
        $this->write($client, $token, 'POST', "/api/missions/$id/interventions", ['interventionTypeId' => $type->getId(), 'primaryFirmId' => $firm->getId(), 'representativePresent' => false], ['X-Operation-Id' => $sent]);

        $refused = $this->write($client, $token, 'POST', "/api/missions/$id/encoding/complete", ['comment' => 'Sans matériel'], ['X-Required-Operations' => "$sent,$lost"]);
        self::assertSame([409, 'ENCODING_PENDING_OPERATIONS'], [$refused->getStatusCode(), $this->errorCode($refused)]);
        self::assertSame([$lost], json_decode((string) $refused->getContent(), true)['error']['missingOperationIds']);
        self::assertSame('ENCODING_IN_PROGRESS', $this->get($client, $token, "/api/missions/$id")['status']);

        // L'adresse qu'utilise l'application.
        $legacy = $this->write($client, $token, 'POST', "/api/missions/$id/submit", ['noMaterial' => true, 'comment' => 'Sans matériel'], ['X-Required-Operations' => "$sent,$lost"]);
        self::assertSame([409, 'ENCODING_PENDING_OPERATIONS'], [$legacy->getStatusCode(), $this->errorCode($legacy)]);
        self::assertSame('ENCODING_IN_PROGRESS', $this->get($client, $token, "/api/missions/$id")['status']);
        self::assertFalse($this->get($client, $token, '/api/me')['encodingOfflineEnabled'], 'désactivé par défaut');

        $complete = $this->write($client, $token, 'POST', "/api/missions/$id/encoding/complete", ['comment' => 'Sans matériel'], ['X-Required-Operations' => $sent]);
        self::assertSame(200, $complete->getStatusCode(), (string) $complete->getContent());
    }

    public function test_the_loser_of_two_simultaneous_sendings_gets_a_success(): void
    {
        $client = $this->boot();
        [$mission, , $nurse] = $this->mission(MissionStatus::ENCODING_IN_PROGRESS);
        $store = new \App\Service\Operation\ClientOperationStore($this->em->getConnection());
        $subscriber = new \App\EventSubscriber\ClientOperationSubscriber($store, static::getContainer()->get('security.helper'));
        $store->begin($this->op(), (int) $nurse->getId(), (int) $mission->getId(), str_repeat('a', 64));
        $event = fn () => new \Symfony\Component\HttpKernel\Event\ResponseEvent($client->getKernel(), new \Symfony\Component\HttpFoundation\Request(), 1, new Response('', 409));

        $subscriber->onResponse($real = $event());
        self::assertSame(409, $real->getResponse()->getStatusCode(), 'un vrai conflit reste un conflit');
        $store->recordInTransaction($mission);
        $subscriber->onResponse($lost = $event());
        self::assertSame(['replayed' => true, 'id' => $mission->getId()], json_decode((string) $lost->getResponse()->getContent(), true));
    }

    public function test_old_operations_are_purged(): void
    {
        $this->boot();
        [$mission] = $this->mission(MissionStatus::ENCODING_IN_PROGRESS);
        $db = $this->em->getConnection();
        foreach (['-31 days', '-29 days'] as $age) {
            $db->insert('client_operation', ['id' => $this->op(), 'user_id' => 1, 'mission_id' => $mission->getId(), 'fingerprint' => str_repeat('b', 64), 'created_at' => (new \DateTimeImmutable($age))->format('Y-m-d H:i:s')]);
        }
        (new \App\Service\Operation\ClientOperationStore($db))->purge();
        self::assertSame(1, $this->rows('client_operation', (int) $mission->getId()));
    }
}
