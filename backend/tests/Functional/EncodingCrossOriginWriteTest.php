<?php

namespace App\Tests\Functional;

use App\Entity\Firm;
use App\Entity\FirmServiceOffering;
use App\Entity\Hospital;
use App\Entity\InterventionType;
use App\Entity\MaterialItem;
use App\Entity\MaterialLine;
use App\Entity\Mission;
use App\Entity\MissionExecution;
use App\Entity\MissionIntervention;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Incident encodage #1151 (2026-12-03) — the browser application (surgicalhub.be) calls the API
 * (api.surgicalhub.be) cross-origin. Since D-154 every modification / deletion of an intervention
 * or a material line carries `If-Match`; the CORS preflight refused that header (400), so the
 * browser never sent the request ("Network Error") for the instrumentist, the manager and the
 * admin alike. These tests replay the browser exchange: preflight, then the real request with
 * its Origin, for each role — and check the concurrent-modification protection still holds.
 *
 * The representative-presence part pins the PTG case of the incident: the question (and its
 * requirement) follows the firm × type offering, identically for every role; « non renseignée »
 * stays unknown and is a manager / admin correction only.
 */
final class EncodingCrossOriginWriteTest extends WebTestCase
{
    private const PASSWORD = 'EncodageCors1!';
    /** Same shape as the production front origin; allowed by CORS_ALLOW_ORIGIN in .env (test). */
    private const ORIGIN = 'http://127.0.0.1:5181';

    private EntityManagerInterface $em;
    private array $created = ['missions' => [], 'users' => [], 'sites' => [], 'firms' => [], 'items' => [], 'types' => [], 'offerings' => []];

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
            $c->executeStatement("DELETE FROM audit_event WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM material_line WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM mission_intervention WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM mission_execution WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM mission_assignment WHERE mission_id IN ($missions)");
            $c->executeStatement("DELETE FROM mission WHERE id IN ($missions)");
            foreach ($this->created['offerings'] as $id) { $c->executeStatement('DELETE FROM firm_service_offering WHERE id = ?', [$id]); }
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
            ->setEmail('cors-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')
            ->setRoles([$role])
            ->setActive(true)
            ->setFirstname($firstname)
            ->setLastname('Cors');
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

    /** A started mission whose encoding is open (status of #1151 after its reopening). */
    private function mission(User $instrumentist): Mission
    {
        $site = (new Hospital())->setName('CORS-' . bin2hex(random_bytes(3)));
        $this->em->persist($site);
        $surgeon = $this->user('ROLE_SURGEON', 'Marc');
        $startAt = (new \DateTimeImmutable('-3 days'))->setTime(8, 45);
        $m = (new Mission())
            ->setType(MissionType::BLOCK)
            ->setSite($site)
            ->setSurgeon($surgeon)
            ->setCreatedBy($surgeon)
            ->setInstrumentist($instrumentist)
            ->setStartAt($startAt)
            ->setEndAt($startAt->setTime(19, 0))
            ->setStatus(MissionStatus::ENCODING_IN_PROGRESS);
        $this->em->persist($m);
        $execution = (new MissionExecution())->setMission($m);
        $execution->setActualStartAt($startAt);
        $execution->setActualEndAt($startAt->modify('+6 hours'));
        $m->setExecution($execution);
        $this->em->persist($execution);
        $this->em->flush();
        $this->created['sites'][] = $site->getId();
        $this->created['missions'][] = $m->getId();
        return $m;
    }

    private function firm(string $name): Firm
    {
        $firm = (new Firm())->setName($name . ' ' . bin2hex(random_bytes(3)));
        $this->em->persist($firm);
        $this->em->flush();
        $this->created['firms'][] = $firm->getId();
        return $firm;
    }

    private function type(string $code, string $label): InterventionType
    {
        $t = (new InterventionType())->setCode($code . '-' . bin2hex(random_bytes(3)))->setLabel($label)->setActive(true);
        $this->em->persist($t);
        $this->em->flush();
        $this->created['types'][] = $t->getId();
        return $t;
    }

    private function offering(Firm $firm, InterventionType $type, bool $representativeRelevant): void
    {
        $o = (new FirmServiceOffering())->setFirm($firm)->setInterventionType($type)->setActive(true)
            ->setRepresentativePresenceRelevant($representativeRelevant);
        $this->em->persist($o);
        $this->em->flush();
        $this->created['offerings'][] = $o->getId();
    }

    private function item(Firm $firm, string $label): MaterialItem
    {
        $item = (new MaterialItem())->setFirm($firm)->setReferenceCode('CORS-' . bin2hex(random_bytes(3)))->setLabel($label)->setUnit('u');
        $this->em->persist($item);
        $this->em->flush();
        $this->created['items'][] = $item->getId();
        return $item;
    }

    /** The browser's request: its Origin, the bearer token, and If-Match when a version was read. */
    private function send(KernelBrowser $client, string $token, string $method, string $uri, ?array $body = null, ?int $ifMatch = null): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ORIGIN' => self::ORIGIN];
        if ($ifMatch !== null) {
            $server['HTTP_IF_MATCH'] = '"' . $ifMatch . '"';
        }
        $client->request($method, $uri, server: $server, content: $body === null ? null : json_encode($body));
        return $client->getResponse();
    }

    /** The CORS preflight the browser sends before a PATCH / DELETE carrying If-Match. */
    private function preflight(KernelBrowser $client, string $method, string $uri): Response
    {
        $client->request('OPTIONS', $uri, server: [
            'HTTP_ORIGIN' => self::ORIGIN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type,if-match',
        ]);
        return $client->getResponse();
    }

    private function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true) ?? [];
    }

    private function errorCode(Response $response): ?string
    {
        return $this->json($response)['error']['code'] ?? null;
    }

    // ── CORS preflight ────────────────────────────────────────────────────────

    public function test_the_browser_preflight_accepts_if_match_on_every_versioned_write(): void
    {
        $client = $this->boot();
        foreach (['PATCH', 'DELETE'] as $method) {
            foreach (['/api/missions/1151/interventions/447', '/api/missions/1151/material-lines/748'] as $uri) {
                $response = $this->preflight($client, $method, $uri);
                self::assertLessThan(300, $response->getStatusCode(), "$method $uri : preflight refusé ({$response->getStatusCode()})");
                self::assertSame(self::ORIGIN, $response->headers->get('Access-Control-Allow-Origin'), "$method $uri");
                $allowed = array_map('trim', explode(',', strtolower((string) $response->headers->get('Access-Control-Allow-Headers'))));
                foreach (['if-match', 'authorization', 'content-type'] as $header) {
                    self::assertContains($header, $allowed, "$method $uri : en-tête $header autorisé");
                }
                self::assertStringContainsString($method, (string) $response->headers->get('Access-Control-Allow-Methods'));
            }
        }
    }

    public function test_a_header_the_application_never_sends_is_still_refused(): void
    {
        $client = $this->boot();
        $client->request('OPTIONS', '/api/missions/1151/interventions/447', server: [
            'HTTP_ORIGIN' => self::ORIGIN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'DELETE',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,x-unexpected-header',
        ]);
        self::assertSame(Response::HTTP_BAD_REQUEST, $client->getResponse()->getStatusCode(), 'la liste reste fermée : seul If-Match est ajouté');
    }

    // ── Modification et suppression, chaque rôle ──────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function editors(): iterable
    {
        yield 'instrumentiste de la mission' => ['ROLE_INSTRUMENTIST'];
        yield 'manager' => ['ROLE_MANAGER'];
        yield 'administrateur' => ['ROLE_ADMIN'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('editors')]
    public function test_each_editor_modifies_and_deletes_interventions_and_material_with_if_match(string $role): void
    {
        $client = $this->boot();
        $instrumentist = $this->user('ROLE_INSTRUMENTIST', 'Diane');
        $actor = $role === 'ROLE_INSTRUMENTIST' ? $instrumentist : $this->user($role, 'Correcteur');
        $mission = $this->mission($instrumentist);
        $id = (int) $mission->getId();
        $smith = $this->firm('Smith & Nephew');
        $arthrex = $this->firm('Arthrex');
        $ptg = $this->type('PTG', 'Prothèse totale de genou');
        $lca = $this->type('LCA', 'Ligamentoplastie LCA');
        $this->offering($smith, $ptg, false);
        $this->offering($arthrex, $lca, false);
        $knee = $this->item($smith, 'Prothèse de genou');
        $button = $this->item($arthrex, 'Bouton de fixation');
        $token = $this->login($client, $actor);

        // Le cas #1151 : deux PTG (dont un doublon), un bouton rattaché à la mauvaise intervention.
        $first = $this->json($this->send($client, $token, 'POST', "/api/missions/$id/interventions", ['interventionTypeId' => $ptg->getId(), 'primaryFirmId' => $smith->getId(), 'orderIndex' => 0]));
        $duplicate = $this->send($client, $token, 'POST', "/api/missions/$id/interventions", ['interventionTypeId' => $ptg->getId(), 'primaryFirmId' => $smith->getId(), 'orderIndex' => 1]);
        self::assertSame(Response::HTTP_CREATED, $duplicate->getStatusCode(), (string) $duplicate->getContent());
        $duplicateId = $this->json($duplicate)['id'];
        $line = $this->json($this->send($client, $token, 'POST', "/api/missions/$id/material-lines", ['itemId' => $button->getId(), 'missionInterventionId' => $first['id'], 'quantity' => '1']));
        $kneeLine = $this->json($this->send($client, $token, 'POST', "/api/missions/$id/material-lines", ['itemId' => $knee->getId(), 'missionInterventionId' => $first['id'], 'quantity' => '1']));

        // Correction : le doublon devient la LCA Arthrex, le bouton y est déplacé (PATCH + If-Match).
        $patched = $this->send($client, $token, 'PATCH', "/api/missions/$id/interventions/$duplicateId", ['interventionTypeId' => $lca->getId(), 'primaryFirmId' => $arthrex->getId()], ifMatch: 1);
        self::assertSame(Response::HTTP_NO_CONTENT, $patched->getStatusCode(), (string) $patched->getContent());
        self::assertSame(self::ORIGIN, $patched->headers->get('Access-Control-Allow-Origin'), 'réponse lisible par le navigateur');
        $moved = $this->send($client, $token, 'PATCH', "/api/missions/$id/material-lines/{$line['id']}", ['missionInterventionId' => $duplicateId], ifMatch: $line['version']);
        self::assertSame(Response::HTTP_OK, $moved->getStatusCode(), (string) $moved->getContent());

        // Protection contre les modifications concurrentes conservée : version périmée → 409, rien supprimé.
        $stale = $this->send($client, $token, 'DELETE', "/api/missions/$id/material-lines/{$kneeLine['id']}", ifMatch: $kneeLine['version'] + 5);
        self::assertSame(Response::HTTP_CONFLICT, $stale->getStatusCode(), (string) $stale->getContent());
        self::assertSame('ENCODING_CONCURRENT_MODIFICATION', $this->errorCode($stale));
        self::assertSame(self::ORIGIN, $stale->headers->get('Access-Control-Allow-Origin'), 'le 409 est lisible : message affiché, pas « Network Error »');
        $this->em->clear();
        self::assertNotNull($this->em->find(MaterialLine::class, $kneeLine['id']), 'ligne conservée après un 409');

        // Suppressions avec la version lue : matériel, puis intervention (et son matériel).
        $deletedLine = $this->send($client, $token, 'DELETE', "/api/missions/$id/material-lines/{$kneeLine['id']}", ifMatch: $kneeLine['version']);
        self::assertSame(Response::HTTP_NO_CONTENT, $deletedLine->getStatusCode(), (string) $deletedLine->getContent());
        $deletedIntervention = $this->send($client, $token, 'DELETE', "/api/missions/$id/interventions/{$first['id']}", ifMatch: 1);
        self::assertSame(Response::HTTP_NO_CONTENT, $deletedIntervention->getStatusCode(), (string) $deletedIntervention->getContent());

        $this->em->clear();
        self::assertNull($this->em->find(MaterialLine::class, $kneeLine['id']));
        self::assertNull($this->em->find(MissionIntervention::class, $first['id']));
        $kept = $this->em->find(MissionIntervention::class, $duplicateId);
        self::assertSame($lca->getId(), $kept->getInterventionType()->getId());
        self::assertSame($arthrex->getId(), $kept->getPrimaryFirm()->getId());
        self::assertSame($duplicateId, $this->em->find(MaterialLine::class, $line['id'])->getMissionIntervention()->getId(), 'bouton rattaché à la LCA');
        self::assertSame(MissionStatus::ENCODING_IN_PROGRESS, $this->em->find(Mission::class, $id)->getStatus(), 'aucune transition');
    }

    // ── Présence du délégué (PTG Smith & Nephew) ──────────────────────────────

    public function test_representative_presence_follows_the_offering_for_every_role_and_unknown_never_becomes_absent(): void
    {
        $client = $this->boot();
        $instrumentist = $this->user('ROLE_INSTRUMENTIST', 'Diane');
        $admin = $this->user('ROLE_ADMIN', 'Admin');
        $mission = $this->mission($instrumentist);
        $id = (int) $mission->getId();
        $ptg = $this->type('PTG', 'Prothèse totale de genou');
        $smith = $this->firm('Smith & Nephew');
        $this->offering($smith, $ptg, false);
        $medacta = $this->firm('Medacta');
        $this->offering($medacta, $ptg, true);
        $instrToken = $this->login($client, $instrumentist);
        $adminToken = $this->login($client, $admin);

        // PTG × Smith & Nephew, prestation sans impact délégué : aucune réponse exigée, pour personne.
        foreach ([$instrToken, $adminToken] as $token) {
            $r = $this->send($client, $token, 'POST', "/api/missions/$id/interventions", ['interventionTypeId' => $ptg->getId(), 'primaryFirmId' => $smith->getId(), 'orderIndex' => 0]);
            self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());
            self::assertNull($this->json($r)['representativePresent'] ?? null);
        }

        // Prestation où le délégué compte : réponse exigée, pour l'instrumentiste comme pour l'administrateur.
        foreach ([$instrToken, $adminToken] as $token) {
            $missing = $this->send($client, $token, 'POST', "/api/missions/$id/interventions", ['interventionTypeId' => $ptg->getId(), 'primaryFirmId' => $medacta->getId(), 'orderIndex' => 0]);
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $missing->getStatusCode(), (string) $missing->getContent());
        }
        $byInstrumentist = $this->send($client, $instrToken, 'POST', "/api/missions/$id/interventions", ['interventionTypeId' => $ptg->getId(), 'primaryFirmId' => $medacta->getId(), 'orderIndex' => 0, 'representativePresent' => true]);
        self::assertSame(Response::HTTP_CREATED, $byInstrumentist->getStatusCode(), (string) $byInstrumentist->getContent());
        $interventionId = $this->json($byInstrumentist)['id'];

        // « Information non renseignée » : correction manager / administrateur seulement.
        $forbidden = $this->send($client, $instrToken, 'PATCH', "/api/missions/$id/interventions/$interventionId", ['representativePresent' => null, 'representativePresenceUnknown' => true], ifMatch: 1);
        self::assertSame(Response::HTTP_FORBIDDEN, $forbidden->getStatusCode(), (string) $forbidden->getContent());

        // L'administrateur corrige : absent, puis inconnu (jamais « absent » par défaut), puis présent.
        $version = 1;
        foreach ([[false, false], [null, true], [true, false]] as [$answer, $unknown]) {
            $body = ['representativePresent' => $answer] + ($unknown ? ['representativePresenceUnknown' => true] : []);
            $r = $this->send($client, $adminToken, 'PATCH', "/api/missions/$id/interventions/$interventionId", $body, ifMatch: $version);
            self::assertSame(Response::HTTP_NO_CONTENT, $r->getStatusCode(), (string) $r->getContent());
            $this->em->clear();
            $stored = $this->em->find(MissionIntervention::class, $interventionId);
            self::assertSame($answer, $stored->getRepresentativePresent(), 'réponse enregistrée telle quelle : ' . var_export($answer, true));
            $version = $stored->getVersion();
        }
    }
}
