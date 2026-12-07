<?php

namespace App\Tests\Functional;

use App\Entity\Firm;
use App\Entity\FirmServiceOffering;
use App\Entity\Hospital;
use App\Entity\InterventionType;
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
 * D-193 — l'écran d'encodage expose, pour chaque intervention réelle, l'état de la présence du
 * délégué calculé par le backend (donnée enregistrée × politique de la prestation) :
 * PRESENT, ABSENT, UNKNOWN (pertinente mais non renseignée — jamais une absence) ou
 * NOT_APPLICABLE. Catalogue fictif calqué sur la production : LCA × Arthrex et PTG × Medacta
 * rendent la présence pertinente, PTG × Smith & Nephew non.
 */
final class RepresentativePresenceStateD193Test extends WebTestCase
{
    private const PASSWORD = 'D193Delegue1!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var array<string, list<int>> */
    private array $created = ['missions' => [], 'users' => [], 'sites' => [], 'firms' => [], 'types' => [], 'offerings' => []];

    private User $instrumentist;
    private User $manager;
    private User $admin;
    private User $surgeon;
    /** @var array<string, int> */
    private array $firm = [];
    /** @var array<string, int> */
    private array $type = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $this->instrumentist = $this->user('ROLE_INSTRUMENTIST', 'Diane');
        $this->manager = $this->user('ROLE_MANAGER', 'Marc');
        $this->admin = $this->user('ROLE_ADMIN', 'Alice');
        $this->surgeon = $this->user('ROLE_SURGEON', 'Denis');

        $suffix = bin2hex(random_bytes(3));
        foreach (['arthrex' => 'Arthrex', 'medacta' => 'Medacta', 'sn' => 'Smith & Nephew', 'other' => 'Firme sans prestation'] as $k => $name) {
            $f = (new Firm())->setName("$name D193 $suffix");
            $this->em->persist($f);
            $this->em->flush();
            $this->firm[$k] = (int) $f->getId();
            $this->created['firms'][] = $f->getId();
        }
        foreach (['lca' => ['LCA', 'Ligamentoplastie du LCA'], 'ptg' => ['PTG', 'Prothèse totale de genou']] as $k => [$code, $label]) {
            $t = (new InterventionType())->setCode("$code-$suffix")->setLabel($label)->setActive(true);
            $this->em->persist($t);
            $this->em->flush();
            $this->type[$k] = (int) $t->getId();
            $this->created['types'][] = $t->getId();
        }
        $this->offering('arthrex', 'lca', true);
        $this->offering('medacta', 'ptg', true);
        $this->offering('sn', 'ptg', false);
    }

    protected function tearDown(): void
    {
        $c = $this->em->getConnection();
        $m = implode(',', array_map('intval', $this->created['missions'])) ?: '0';
        $u = implode(',', array_map('intval', $this->created['users'])) ?: '0';
        foreach ([
            "DELETE FROM notification_dispatch WHERE recipient_user_id IN ($u) OR mission_id IN ($m)",
            "DELETE FROM notification_event WHERE user_id IN ($u) OR mission_id IN ($m)",
            "DELETE FROM outbound_notification WHERE recipient_user_id IN ($u) OR mission_id IN ($m)",
            "DELETE FROM audit_event WHERE mission_id IN ($m)",
            "DELETE FROM mission_intervention WHERE mission_id IN ($m)",
            "DELETE FROM mission_execution WHERE mission_id IN ($m)",
            "DELETE FROM mission_assignment WHERE mission_id IN ($m)",
            "DELETE FROM mission WHERE id IN ($m)",
        ] as $sql) {
            $c->executeStatement($sql);
        }
        foreach (['offerings' => 'firm_service_offering', 'types' => 'intervention_type', 'firms' => 'firm', 'sites' => 'hospital'] as $k => $table) {
            foreach ($this->created[$k] as $id) {
                $c->executeStatement("DELETE FROM $table WHERE id = ?", [$id]);
            }
        }
        $c->executeStatement("DELETE FROM refresh_tokens WHERE username IN (SELECT email FROM user WHERE id IN ($u))");
        $c->executeStatement("DELETE FROM user WHERE id IN ($u)");
        parent::tearDown();
    }

    public function test_les_quatre_etats_sont_servis_identiquement_a_chaque_role(): void
    {
        $id = $this->mission();
        $ti = $this->token($this->instrumentist);
        $tm = $this->token($this->manager);

        // Saisie réelle par l'instrumentiste : la question n'est posée que si la prestation la rend pertinente.
        $lca = $this->create($ti, $id, 'lca', 'arthrex', ['representativePresent' => true]);
        $medacta = $this->create($ti, $id, 'ptg', 'medacta', ['representativePresent' => false]);
        $sn = $this->create($ti, $id, 'ptg', 'sn', []);
        // Correction manager : information inconnue enregistrée inconnue (D-172), jamais « non ».
        $unknown = $this->create($tm, $id, 'ptg', 'medacta', ['representativePresent' => null, 'representativePresenceUnknown' => true]);
        // Donnée historique : réponse enregistrée alors que la prestation ne pose pas (ou plus) la question.
        $legacy = $this->legacyIntervention($id, 'other', 'ptg', true);
        $legacyNull = $this->legacyIntervention($id, 'medacta', 'ptg', null);

        $expected = [
            $lca => ['PRESENT', true],
            $medacta => ['ABSENT', false],
            $sn => ['NOT_APPLICABLE', null],
            $unknown => ['UNKNOWN', null],
            $legacy => ['NOT_APPLICABLE', true],
            $legacyNull => ['UNKNOWN', null],
        ];

        foreach (['instrumentiste' => $ti, 'manager' => $tm, 'administrateur' => $this->token($this->admin), 'chirurgien' => $this->token($this->surgeon)] as $role => $token) {
            $encoding = $this->ok($this->send($token, 'GET', "/api/missions/$id/encoding"), 200, "encodage ($role)");
            $entries = $this->byId(array_filter($encoding['entries'], static fn (array $e) => $e['kind'] === 'INTERVENTION'));
            $legacyList = $this->byId($encoding['interventions']);
            foreach ($expected as $interventionId => [$state, $raw]) {
                self::assertSame($state, $entries[$interventionId]['representativePresenceState'] ?? 'absent', "$role : état de l'entrée $interventionId");
                self::assertSame($raw, $entries[$interventionId]['representativePresent'], "$role : donnée brute $interventionId");
                self::assertSame($state, $legacyList[$interventionId]['representativePresenceState'] ?? 'absent', "$role : état de l'intervention $interventionId");
            }
        }
    }

    public function test_l_etat_suit_immediatement_une_modification_via_modifier_l_intervention(): void
    {
        $id = $this->mission();
        $ti = $this->token($this->instrumentist);
        $tm = $this->token($this->manager);
        $lca = $this->create($ti, $id, 'lca', 'arthrex', ['representativePresent' => true]);
        self::assertSame('PRESENT', $this->state($tm, $id, $lca));

        $this->ok($this->send($tm, 'PATCH', "/api/missions/$id/interventions/$lca", ['representativePresent' => false], $this->version($tm, $id, $lca)), 204, 'absent');
        self::assertSame('ABSENT', $this->state($tm, $id, $lca));

        $this->ok($this->send($tm, 'PATCH', "/api/missions/$id/interventions/$lca", ['representativePresent' => null, 'representativePresenceUnknown' => true], $this->version($tm, $id, $lca)), 204, 'inconnu');
        self::assertSame('UNKNOWN', $this->state($tm, $id, $lca));

        $this->ok($this->send($ti, 'PATCH', "/api/missions/$id/interventions/$lca", ['representativePresent' => true], $this->version($ti, $id, $lca)), 204, 'présent');
        self::assertSame('PRESENT', $this->state($ti, $id, $lca));

        // Changer de firme vers une prestation sans question : non applicable (la réponse est retirée par le client).
        $this->ok($this->send($tm, 'PATCH', "/api/missions/$id/interventions/$lca", ['interventionTypeId' => $this->type['ptg'], 'primaryFirmId' => $this->firm['sn'], 'representativePresent' => null], $this->version($tm, $id, $lca)), 204, 'firme');
        self::assertSame('NOT_APPLICABLE', $this->state($tm, $id, $lca));
    }

    public function test_une_intervention_sans_firme_est_non_applicable(): void
    {
        $id = $this->mission();
        $m = $this->em->find(Mission::class, $id);
        $i = (new MissionIntervention())->setMission($m)->setCode('LCA')->setLabel('Ligamentoplastie du LCA')->setOrderIndex(0)
            ->setInterventionType($this->em->find(InterventionType::class, $this->type['lca']))->setWithoutFirm(true);
        $this->em->persist($i);
        $this->em->flush();

        self::assertSame('NOT_APPLICABLE', $this->state($this->token($this->manager), $id, (int) $i->getId()));
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    private function user(string $role, string $firstname): User
    {
        $u = (new User())->setEmail('d193-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true)
            ->setFirstname($firstname)->setLastname('Fictif');
        $u->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($u, self::PASSWORD));
        $this->em->persist($u);
        $this->em->flush();
        $this->created['users'][] = $u->getId();

        return $u;
    }

    private function offering(string $firm, string $type, bool $relevant): void
    {
        $o = (new FirmServiceOffering())->setFirm($this->em->find(Firm::class, $this->firm[$firm]))
            ->setInterventionType($this->em->find(InterventionType::class, $this->type[$type]))
            ->setActive(true)->setRepresentativePresenceRelevant($relevant);
        $this->em->persist($o);
        $this->em->flush();
        $this->created['offerings'][] = $o->getId();
    }

    /** Mission fictive, encodage ouvert, un site par mission (jamais une prestation multi-salles). */
    private function mission(): int
    {
        $site = (new Hospital())->setName('D193-' . bin2hex(random_bytes(4)));
        $this->em->persist($site);
        $start = (new \DateTimeImmutable('-3 days'))->setTime(8, 0);
        $m = (new Mission())->setType(MissionType::BLOCK)->setSite($site)
            ->setSurgeon($this->surgeon)->setCreatedBy($this->manager)->setInstrumentist($this->instrumentist)
            ->setStartAt($start)->setEndAt($start->modify('+9 hours'))->setStatus(MissionStatus::ENCODING_IN_PROGRESS);
        $e = (new MissionExecution())->setMission($m);
        $e->setActualStartAt($start);
        $e->setActualEndAt($start->modify('+8 hours'));
        $m->setExecution($e);
        $this->em->persist($m);
        $this->em->persist($e);
        $this->em->flush();
        $this->created['sites'][] = $site->getId();
        $this->created['missions'][] = $m->getId();

        return (int) $m->getId();
    }

    private function legacyIntervention(int $missionId, string $firm, string $type, ?bool $present): int
    {
        $t = $this->em->find(InterventionType::class, $this->type[$type]);
        $i = (new MissionIntervention())->setMission($this->em->find(Mission::class, $missionId))->setCode((string) $t->getCode())->setLabel((string) $t->getLabel())
            ->setOrderIndex(50 + count($this->created['missions']))->setInterventionType($t)
            ->setPrimaryFirm($this->em->find(Firm::class, $this->firm[$firm]))->setRepresentativePresent($present);
        $this->em->persist($i);
        $this->em->flush();

        return (int) $i->getId();
    }

    private function create(string $token, int $missionId, string $type, string $firm, array $presence): int
    {
        $body = ['interventionTypeId' => $this->type[$type], 'primaryFirmId' => $this->firm[$firm], 'orderIndex' => 0] + $presence;

        return (int) $this->ok($this->send($token, 'POST', "/api/missions/$missionId/interventions", $body), 201, "création $type × $firm")['id'];
    }

    private function entry(string $token, int $missionId, int $interventionId): array
    {
        $encoding = $this->ok($this->send($token, 'GET', "/api/missions/$missionId/encoding"), 200, 'encodage');
        foreach ($encoding['entries'] as $e) {
            if ($e['kind'] === 'INTERVENTION' && $e['id'] === $interventionId) {
                return $e;
            }
        }
        self::fail("Intervention $interventionId absente de l'encodage");
    }

    private function state(string $token, int $missionId, int $interventionId): ?string
    {
        return $this->entry($token, $missionId, $interventionId)['representativePresenceState'] ?? null;
    }

    private function version(string $token, int $missionId, int $interventionId): ?int
    {
        return $this->entry($token, $missionId, $interventionId)['version'] ?? null;
    }

    /** @return array<int, array<string, mixed>> */
    private function byId(array $list): array
    {
        $out = [];
        foreach ($list as $e) {
            $out[(int) $e['id']] = $e;
        }

        return $out;
    }

    private function token(User $user): string
    {
        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $user->getEmail(), 'password' => self::PASSWORD]));

        return json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
    }

    private function send(string $token, string $method, string $uri, ?array $body = null, ?int $ifMatch = null): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        if ($ifMatch !== null) {
            $server['HTTP_IF_MATCH'] = '"' . $ifMatch . '"';
        }
        $this->client->request($method, $uri, server: $server, content: $body === null ? null : json_encode($body));

        return $this->client->getResponse();
    }

    private function ok(Response $r, int $status, string $what): array
    {
        self::assertSame($status, $r->getStatusCode(), $what . ' : ' . $r->getContent());

        return json_decode((string) $r->getContent(), true) ?? [];
    }
}
