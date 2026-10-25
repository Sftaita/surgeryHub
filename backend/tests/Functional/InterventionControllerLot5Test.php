<?php

namespace App\Tests\Functional;

use App\Entity\AuditEvent;
use App\Entity\Firm;
use App\Entity\FirmServiceOffering;
use App\Entity\Hospital;
use App\Entity\InterventionType;
use App\Entity\InterventionTypeRequest;
use App\Entity\Mission;
use App\Entity\MissionIntervention;
use App\Entity\MissionInterventionDraft;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\SchedulePrecision;
use App\Message\CatalogueRequestCreatedMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Lot 5 (D-068) — MissionIntervention rattachée au référentiel InterventionType +
 * primaryFirm facultative ; InterventionTypeRequest ("demande de nouveau type") quand
 * aucun type actif ne correspond, au lieu d'un fallback texte accepté comme catalogué
 * (précédent direct : MaterialItemRequest).
 */
final class InterventionControllerLot5Test extends WebTestCase
{
    private const PASSWORD = 'Lot5Test15!';
    private const TZ = 'Europe/Brussels';

    private EntityManagerInterface $em;
    private array $createdIds = [
        'missions' => [], 'users' => [], 'sites' => [], 'firms' => [], 'types' => [], 'requests' => [], 'offerings' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        if (isset($this->em) && $this->em->isOpen()) {
            // EPIC Revue instrumentiste, Lot 3 — POST intervention-type-requests crée
            // désormais aussi un MissionInterventionDraft (FK vers la demande, jamais
            // supprimé automatiquement — voir MissionInterventionDraft, "jamais
            // supprimée") et un AuditEvent (FK vers la mission) : les deux doivent être
            // retirés avant la demande/la mission elles-mêmes, sinon violation de
            // contrainte FK.
            foreach ($this->createdIds['missions'] as $missionId) {
                foreach ($this->em->getRepository(AuditEvent::class)->findBy(['mission' => $missionId]) as $evt) {
                    $this->em->remove($evt);
                }
            }
            $this->em->flush();
            foreach ($this->createdIds['requests'] as $id) {
                $req = $this->em->find(InterventionTypeRequest::class, $id);
                if ($req !== null && $req->getDraft() !== null) {
                    $this->em->remove($req->getDraft());
                }
            }
            $this->em->flush();
            foreach ($this->createdIds['requests'] as $id) {
                $e = $this->em->find(InterventionTypeRequest::class, $id);
                if ($e !== null) { $this->em->remove($e); }
            }
            $this->em->flush();
            foreach ($this->createdIds['missions'] as $id) {
                $m = $this->em->find(Mission::class, $id);
                if ($m !== null) {
                    foreach ($m->getInterventions() as $i) { $this->em->remove($i); }
                }
            }
            $this->em->flush();
            foreach ($this->createdIds['missions'] as $id) {
                $e = $this->em->find(Mission::class, $id);
                if ($e !== null) { foreach ($this->em->getRepository(\App\Entity\MissionAssignment::class)->findBy(['mission' => $e]) as $a) { $this->em->remove($a); } $this->em->remove($e); } // D-150 — affectation history first
            }
            $this->em->flush();
            foreach ($this->createdIds['offerings'] as $id) {
                $e = $this->em->find(FirmServiceOffering::class, $id);
                if ($e !== null) { $this->em->remove($e); }
            }
            $this->em->flush();
            foreach ($this->createdIds['types'] as $id) {
                $e = $this->em->find(InterventionType::class, $id);
                if ($e !== null) { $this->em->remove($e); }
            }
            foreach ($this->createdIds['firms'] as $id) {
                $e = $this->em->find(Firm::class, $id);
                if ($e !== null) { $this->em->remove($e); }
            }
            $this->em->flush();
            foreach ($this->createdIds['users'] as $id) {
                $e = $this->em->find(User::class, $id);
                if ($e !== null) { $this->em->remove($e); }
            }
            foreach ($this->createdIds['sites'] as $id) {
                $e = $this->em->find(Hospital::class, $id);
                if ($e !== null) { $this->em->remove($e); }
            }
            $this->em->flush();
        }
        parent::tearDown();
    }

    private function boot(): KernelBrowser
    {
        $client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        return $client;
    }

    private function createUser(string $role): User
    {
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $u = new User();
        $u->setEmail('lot5-' . bin2hex(random_bytes(4)) . '@surgicalhub.test');
        $u->setRoles([$role]);
        $u->setActive(true);
        $u->setFirstname('Lot5');
        $u->setLastname('Test');
        $u->setPassword($hasher->hashPassword($u, self::PASSWORD));
        $this->em->persist($u);
        $this->em->flush();
        $this->createdIds['users'][] = $u->getId();
        return $u;
    }

    private function login(KernelBrowser $client, User $user): string
    {
        $client->request('POST', '/api/auth/login',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $user->getEmail(), 'password' => self::PASSWORD]),
        );
        $data = json_decode((string) $client->getResponse()->getContent(), true) ?? [];
        self::assertArrayHasKey('token', $data, 'Login failed: ' . $client->getResponse()->getContent());
        return $data['token'];
    }

    private function request(KernelBrowser $client, string $method, string $uri, ?string $token = null, ?array $body = null): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }
        $client->request($method, $uri, server: $server, content: $body !== null ? json_encode($body) : null);
        return $client->getResponse();
    }

    private function makeSite(): Hospital
    {
        $h = new Hospital();
        $h->setName('Lot5Site-' . bin2hex(random_bytes(3)));
        $this->em->persist($h);
        $this->em->flush();
        $this->createdIds['sites'][] = $h->getId();
        return $h;
    }

    private function makeFirm(bool $active = true): Firm
    {
        $f = new Firm();
        $f->setName('Lot5Firm-' . bin2hex(random_bytes(3)));
        $f->setActive($active);
        $this->em->persist($f);
        $this->em->flush();
        $this->createdIds['firms'][] = $f->getId();
        return $f;
    }

    private function makeType(bool $active = true): InterventionType
    {
        $t = new InterventionType();
        $t->setCode('LOT5-' . bin2hex(random_bytes(4)));
        $t->setLabel('Type Lot5 ' . bin2hex(random_bytes(2)));
        $t->setActive($active);
        $this->em->persist($t);
        $this->em->flush();
        $this->createdIds['types'][] = $t->getId();
        return $t;
    }

    private function makeOffering(Firm $firm, InterventionType $type, bool $representativePresenceRelevant): FirmServiceOffering
    {
        $o = new FirmServiceOffering();
        $o->setFirm($firm);
        $o->setInterventionType($type);
        $o->setRepresentativePresenceRelevant($representativePresenceRelevant);
        $this->em->persist($o);
        $this->em->flush();
        $this->createdIds['offerings'][] = $o->getId();
        return $o;
    }

    /** Mission ASSIGNED, démarrée (startAt passé), instrumentiste = $instr — encodage autorisé. */
    private function makeEncodableMission(User $surgeon, User $instr, Hospital $site): Mission
    {
        $m = new Mission();
        $m->setStatus(MissionStatus::ASSIGNED);
        $m->setType(MissionType::BLOCK);
        $m->setSchedulePrecision(SchedulePrecision::EXACT);
        $m->setSurgeon($surgeon);
        $m->setInstrumentist($instr);
        $m->setSite($site);
        $m->setCreatedBy($surgeon);
        $now = new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
        $m->setStartAt($now->modify('-1 hour'));
        $m->setEndAt($now->modify('+2 hours'));
        $this->em->persist($m);
        $this->em->flush();
        $this->createdIds['missions'][] = $m->getId();
        return $m;
    }

    private function bootMissionScenario(): array
    {
        $client = $this->boot();
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr = $this->createUser('ROLE_INSTRUMENTIST');
        $site = $this->makeSite();
        $mission = $this->makeEncodableMission($surgeon, $instr, $site);
        $token = $this->login($client, $instr);
        return [$client, $mission, $token, $instr];
    }

    // ── Création ──────────────────────────────────────────────────────

    public function test_create_with_type_and_primary_firm_succeeds(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(),
            'primaryFirmId' => $firm->getId(),
            'orderIndex' => 0,
        ]);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), $response->getContent());
        $id = json_decode($response->getContent(), true)['id'];

        $this->em->clear();
        $intervention = $this->em->find(MissionIntervention::class, $id);
        self::assertNotNull($intervention);
        self::assertSame($type->getId(), $intervention->getInterventionType()?->getId());
        self::assertSame($firm->getId(), $intervention->getPrimaryFirm()?->getId());
        // code/label = instantané dérivé du type, jamais fourni par le client
        self::assertSame($type->getCode(), $intervention->getCode());
        self::assertSame($type->getLabel(), $intervention->getLabel());
    }

    /**
     * Refonte Catalogue/Prestations (D-092) — donnée factuelle, jamais un champ
     * financier : la réponse ne contient que id/orderIndex/representativePresent, aucun
     * montant, cohérent avec "l'instrumentiste ne voit jamais tarif/montant/règle".
     */
    public function test_create_and_update_round_trip_representative_present(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();

        $createResponse = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(),
            'primaryFirmId' => $firm->getId(),
            'orderIndex' => 0,
            'representativePresent' => true,
        ]);
        self::assertSame(Response::HTTP_CREATED, $createResponse->getStatusCode(), $createResponse->getContent());
        $createBody = json_decode($createResponse->getContent(), true);
        self::assertArrayHasKey('representativePresent', $createBody);
        self::assertTrue($createBody['representativePresent']);
        self::assertArrayNotHasKey('unitAmount', $createBody);
        self::assertArrayNotHasKey('totalAmount', $createBody);
        $id = $createBody['id'];

        $this->em->clear();
        $intervention = $this->em->find(MissionIntervention::class, $id);
        self::assertTrue($intervention->getRepresentativePresent());

        $updateResponse = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'representativePresent' => false,
        ]);
        self::assertSame(Response::HTTP_NO_CONTENT, $updateResponse->getStatusCode(), $updateResponse->getContent());

        $this->em->clear();
        $intervention = $this->em->find(MissionIntervention::class, $id);
        self::assertFalse($intervention->getRepresentativePresent());
    }

    public function test_create_defaults_representative_present_to_null_when_not_provided(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, ['primaryFirmId' => $this->makeFirm()->getId(), 
            'interventionTypeId' => $type->getId(),
            'orderIndex' => 0,
        ]);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), $response->getContent());
        $id = json_decode($response->getContent(), true)['id'];

        $this->em->clear();
        $intervention = $this->em->find(MissionIntervention::class, $id);
        self::assertNull($intervention->getRepresentativePresent());
    }

    // ── Défense serveur : réponse délégué obligatoire quand la prestation l'exige ────

    public function test_create_is_rejected_with_422_when_offering_requires_representative_presence_and_none_provided(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();
        $this->makeOffering($firm, $type, true);

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(),
            'primaryFirmId' => $firm->getId(),
            'orderIndex' => 0,
        ]);

        self::assertSame(422, $response->getStatusCode(), $response->getContent());
        self::assertStringContainsString($firm->getName(), (string) $response->getContent());
    }

    public function test_create_succeeds_with_true_or_false_when_offering_requires_representative_presence(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();
        $this->makeOffering($firm, $type, true);

        foreach ([true, false] as $answer) {
            $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
                'interventionTypeId' => $type->getId(),
                'primaryFirmId' => $firm->getId(),
                'orderIndex' => 0,
                'representativePresent' => $answer,
            ]);
            self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), $response->getContent());
        }
    }

    public function test_create_accepts_null_representative_present_when_offering_does_not_require_it(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();
        $this->makeOffering($firm, $type, false);

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(),
            'primaryFirmId' => $firm->getId(),
            'orderIndex' => 0,
        ]);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), $response->getContent());
    }

    public function test_update_touching_type_is_rejected_with_422_when_new_offering_requires_unanswered_representative_presence(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $irrelevantType = $this->makeType();
        $relevantType = $this->makeType();
        $firm = $this->makeFirm();
        $this->makeOffering($firm, $irrelevantType, false);
        $this->makeOffering($firm, $relevantType, true);

        $createResponse = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $irrelevantType->getId(),
            'primaryFirmId' => $firm->getId(),
            'orderIndex' => 0,
        ]);
        $id = json_decode($createResponse->getContent(), true)['id'];

        $updateResponse = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'interventionTypeId' => $relevantType->getId(),
        ]);

        self::assertSame(422, $updateResponse->getStatusCode(), $updateResponse->getContent());
    }

    /**
     * Un simple réordonnancement (orderIndex seul, ex: drag & drop) ne doit jamais être
     * bloqué par cette règle même si l'intervention est une ancienne ligne jamais
     * répondue sur une prestation actuellement pertinente — voir le docblock de
     * InterventionService::update() : la contrainte ne se déclenche que si la requête
     * touche réellement type/firme/représentant.
     */
    public function test_update_with_only_order_index_is_never_blocked_by_representative_presence_rule(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();
        $this->makeOffering($firm, $type, true);

        // Ligne "legacy" simulée : créée avec la prestation NON pertinente au départ pour
        // contourner la garde à la création, puis la prestation devient pertinente sans
        // que la ligne ne soit jamais modifiée (représentatif de l'historique réel : une
        // FirmServiceOffering peut devenir pertinente après coup).
        // D-146 bis — la création sans firme n'est plus possible par l'API : la ligne legacy
        // (firme renseignée, réponse délégué jamais donnée) est insérée directement.
        $this->em->clear();
        $intervention = (new MissionIntervention())
            ->setMission($this->em->find(Mission::class, $mission->getId()))
            ->setInterventionType($this->em->find(InterventionType::class, $type->getId()))
            ->setPrimaryFirm($this->em->find(Firm::class, $firm->getId()))
            ->setCode($type->getCode())
            ->setLabel($type->getLabel())
            ->setOrderIndex(0);
        $this->em->persist($intervention);
        $this->em->flush();
        $id = $intervention->getId();

        $reorderResponse = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'orderIndex' => 3,
        ]);

        self::assertSame(Response::HTTP_NO_CONTENT, $reorderResponse->getStatusCode(), $reorderResponse->getContent());
    }

    /**
     * Changement de firme/type vers une prestation devenue non pertinente : la réponse
     * explicitement envoyée à null est acceptée (efface une réponse obsolète) — voir
     * EditInterventionDialog.tsx, section "prestation non pertinente".
     */
    public function test_update_clears_stale_representative_present_when_new_offering_is_not_relevant(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();
        $this->makeOffering($firm, $type, true);

        $createResponse = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(),
            'primaryFirmId' => $firm->getId(),
            'orderIndex' => 0,
            'representativePresent' => true,
        ]);
        $id = json_decode($createResponse->getContent(), true)['id'];

        // D-146 bis — la firme ne peut plus être retirée : on change de firme vers une
        // prestation où la question n'est pas pertinente (aucune prestation configurée).
        $otherFirm = $this->makeFirm();
        $updateResponse = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'primaryFirmId' => $otherFirm->getId(),
            'representativePresent' => null,
        ]);
        self::assertSame(Response::HTTP_NO_CONTENT, $updateResponse->getStatusCode(), $updateResponse->getContent());

        $this->em->clear();
        $intervention = $this->em->find(MissionIntervention::class, $id);
        self::assertSame($otherFirm->getId(), $intervention->getPrimaryFirm()?->getId());
        self::assertNull($intervention->getRepresentativePresent());
    }

    /**
     * D-146 bis — décision métier : chaque intervention est réalisée avec une firme. Une
     * création sans firme est refusée côté serveur (la question est rappelée), même si
     * l'appel contourne l'interface. Une firme absente du catalogue passe par une demande.
     */
    public function test_create_without_primary_firm_is_refused(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(),
            'orderIndex' => 0,
        ]);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), $response->getContent());
        self::assertStringContainsString('Avec quelle firme cette intervention a-t-elle été réalisée ?', json_encode(json_decode($response->getContent(), true), JSON_UNESCAPED_UNICODE));
        $this->em->clear();
        self::assertCount(0, $this->em->getRepository(MissionIntervention::class)->findBy(['mission' => $mission->getId()]));
    }

    public function test_create_without_intervention_type_id_is_rejected(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'orderIndex' => 0,
        ]);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    }

    public function test_create_with_nonexistent_intervention_type_returns_404_with_stable_code(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, ['primaryFirmId' => $this->makeFirm()->getId(), 
            'interventionTypeId' => 999999999,
            'orderIndex' => 0,
        ]);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        self::assertSame('INTERVENTION_TYPE_NOT_FOUND', $body['error']['code']);
    }

    public function test_create_with_inactive_intervention_type_returns_422_with_stable_code(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType(active: false);

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, ['primaryFirmId' => $this->makeFirm()->getId(), 
            'interventionTypeId' => $type->getId(),
            'orderIndex' => 0,
        ]);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        self::assertSame('INTERVENTION_TYPE_INACTIVE', $body['error']['code']);
    }

    public function test_create_with_nonexistent_primary_firm_returns_404_with_stable_code(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(),
            'primaryFirmId' => 999999999,
            'orderIndex' => 0,
        ]);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('PRIMARY_FIRM_NOT_FOUND', json_decode($response->getContent(), true)['error']['code']);
    }

    public function test_create_with_inactive_primary_firm_returns_422_with_stable_code(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm(active: false);

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(),
            'primaryFirmId' => $firm->getId(),
            'orderIndex' => 0,
        ]);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame('PRIMARY_FIRM_INACTIVE', json_decode($response->getContent(), true)['error']['code']);
    }

    // ── Mise à jour ───────────────────────────────────────────────────

    public function test_update_intervention_type_re_derives_code_label_snapshot(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $typeA = $this->makeType();
        $typeB = $this->makeType();

        $created = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, ['primaryFirmId' => $this->makeFirm()->getId(), 
            'interventionTypeId' => $typeA->getId(), 'orderIndex' => 0,
        ]);
        $id = json_decode($created->getContent(), true)['id'];

        $response = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'interventionTypeId' => $typeB->getId(),
        ]);

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), $response->getContent());
        $this->em->clear();
        $intervention = $this->em->find(MissionIntervention::class, $id);
        self::assertSame($typeB->getId(), $intervention->getInterventionType()?->getId());
        self::assertSame($typeB->getCode(), $intervention->getCode());
        self::assertSame($typeB->getLabel(), $intervention->getLabel());
    }

    public function test_update_can_change_but_never_remove_primary_firm(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();

        $created = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, ['primaryFirmId' => $this->makeFirm()->getId(),
            'interventionTypeId' => $type->getId(), 'orderIndex' => 0,
        ]);
        $id = json_decode($created->getContent(), true)['id'];

        $set = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'primaryFirmId' => $firm->getId(),
        ]);
        self::assertSame(Response::HTTP_NO_CONTENT, $set->getStatusCode());
        $this->em->clear();
        self::assertSame($firm->getId(), $this->em->find(MissionIntervention::class, $id)->getPrimaryFirm()?->getId());

        // D-146 bis — retrait explicite (primaryFirmId présent mais null) refusé : la firme
        // de l'intervention reste celle choisie, jamais effacée.
        $remove = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'primaryFirmId' => null,
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $remove->getStatusCode(), $remove->getContent());
        $this->em->clear();
        self::assertSame($firm->getId(), $this->em->find(MissionIntervention::class, $id)->getPrimaryFirm()?->getId());
    }

    public function test_update_with_primary_firm_key_absent_leaves_it_unchanged(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();

        $created = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firm->getId(), 'orderIndex' => 0,
        ]);
        $id = json_decode($created->getContent(), true)['id'];

        // orderIndex seul, primaryFirmId absent du body -> ne doit rien changer sur la firme.
        $response = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'orderIndex' => 3,
        ]);
        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        $this->em->clear();
        $intervention = $this->em->find(MissionIntervention::class, $id);
        self::assertSame($firm->getId(), $intervention->getPrimaryFirm()?->getId());
        self::assertSame(3, $intervention->getOrderIndex());
    }

    public function test_intervention_from_another_mission_is_not_found(): void
    {
        [$client, $missionA, $token, $instr] = $this->bootMissionScenario();
        $site = $this->makeSite();
        $surgeonB = $this->createUser('ROLE_SURGEON');
        $missionB = $this->makeEncodableMission($surgeonB, $instr, $site);
        $type = $this->makeType();

        $created = $this->request($client, 'POST', "/api/missions/{$missionB->getId()}/interventions", $token, ['primaryFirmId' => $this->makeFirm()->getId(), 
            'interventionTypeId' => $type->getId(), 'orderIndex' => 0,
        ]);
        $id = json_decode($created->getContent(), true)['id'];

        // Tentative d'update via l'URL de missionA (mauvaise mission) — doit échouer.
        $response = $this->request($client, 'PATCH', "/api/missions/{$missionA->getId()}/interventions/{$id}", $token, [
            'orderIndex' => 1,
        ]);
        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    // ── Historisation ─────────────────────────────────────────────────

    public function test_intervention_snapshot_stable_after_type_renamed_and_deactivated(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $originalCode = $type->getCode();
        $originalLabel = $type->getLabel();

        $created = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, ['primaryFirmId' => $this->makeFirm()->getId(), 
            'interventionTypeId' => $type->getId(), 'orderIndex' => 0,
        ]);
        $id = json_decode($created->getContent(), true)['id'];

        // Le manager renomme et désactive le type ailleurs dans la configuration.
        $manager = $this->createUser('ROLE_MANAGER');
        $managerToken = $this->login($client, $manager);
        $this->request($client, 'PATCH', "/api/intervention-types/{$type->getId()}", $managerToken, [
            'label' => 'Nouveau libellé complètement différent', 'active' => false,
        ]);

        $this->em->clear();
        $intervention = $this->em->find(MissionIntervention::class, $id);
        self::assertSame($originalCode, $intervention->getCode(), 'le code historique ne doit jamais changer');
        self::assertSame($originalLabel, $intervention->getLabel(), 'le libellé historique ne doit jamais changer');
        self::assertSame($type->getId(), $intervention->getInterventionType()?->getId(), 'la relation reste pointée sur le même type');
    }

    public function test_encoding_read_response_exposes_snapshot_and_live_type_reference(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();

        $firm = $this->makeFirm();
        $created = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, ['primaryFirmId' => $firm->getId(),
            'interventionTypeId' => $type->getId(), 'orderIndex' => 0,
        ]);
        self::assertSame(Response::HTTP_CREATED, $created->getStatusCode());

        $response = $this->request($client, 'GET', "/api/missions/{$mission->getId()}/encoding", $token);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);

        self::assertCount(1, $body['interventions']);
        $itv = $body['interventions'][0];
        self::assertSame($type->getCode(), $itv['code']);
        self::assertSame($type->getLabel(), $itv['label']);
        self::assertSame($type->getId(), $itv['interventionType']['id']);
        self::assertSame($firm->getId(), $itv['primaryFirm']['id']);

        // Le catalogue expose les types actifs pour le picker.
        self::assertNotEmpty($body['catalog']['interventionTypes']);
    }

    // ── D-170 — intervention retirée du référentiel ───────────────────

    private function managerToken(KernelBrowser $client): string
    {
        return $this->login($client, $this->createUser('ROLE_MANAGER'));
    }

    private function catalogTypeIds(KernelBrowser $client, Mission $mission, string $token): array
    {
        $body = json_decode($this->request($client, 'GET', "/api/missions/{$mission->getId()}/encoding", $token)->getContent(), true);
        return array_column($body['catalog']['interventionTypes'], 'id');
    }

    public function test_deactivated_type_leaves_selection_is_rejected_by_api_and_returns_after_reactivation(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();
        $managerToken = $this->managerToken($client);

        self::assertContains($type->getId(), $this->catalogTypeIds($client, $mission, $token));

        $this->request($client, 'POST', "/api/intervention-types/{$type->getId()}/deactivate", $managerToken);
        self::assertNotContains($type->getId(), $this->catalogTypeIds($client, $mission, $token), 'plus proposée aux nouvelles sélections');

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firm->getId(),
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), $response->getContent());
        self::assertSame('INTERVENTION_TYPE_INACTIVE', json_decode($response->getContent(), true)['error']['code']);

        $this->request($client, 'POST', "/api/intervention-types/{$type->getId()}/reactivate", $managerToken);
        self::assertContains($type->getId(), $this->catalogTypeIds($client, $mission, $token));
        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firm->getId(),
        ]);
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), $response->getContent());
    }

    public function test_offering_deactivated_for_a_firm_is_rejected_for_that_firm_only(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firmOff = $this->makeFirm();
        $firmOn = $this->makeFirm();
        $offering = $this->makeOffering($firmOff, $type, false);
        $offering->setActive(false);
        $this->em->flush();
        $this->makeOffering($firmOn, $type, false);

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firmOff->getId(),
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), $response->getContent());
        self::assertSame('FIRM_SERVICE_OFFERING_INACTIVE', json_decode($response->getContent(), true)['error']['code']);

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firmOn->getId(),
        ]);
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), $response->getContent());
        $id = json_decode($response->getContent(), true)['id'];

        // Basculer une ligne existante vers la firme où la prestation est désactivée : refusé.
        $response = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'primaryFirmId' => $firmOff->getId(),
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), $response->getContent());
    }

    public function test_draft_line_with_since_deactivated_type_stays_visible_and_editable_but_type_cannot_be_reselected(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $otherInactive = $this->makeType(false);
        $firmA = $this->makeFirm();
        $firmB = $this->makeFirm();
        $created = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firmA->getId(),
        ]);
        self::assertSame(Response::HTTP_CREATED, $created->getStatusCode(), $created->getContent());
        $id = json_decode($created->getContent(), true)['id'];
        $snapshotLabel = $type->getLabel();

        $this->request($client, 'POST', "/api/intervention-types/{$type->getId()}/deactivate", $this->managerToken($client));

        // Toujours visible dans la mission (instantané + référence au type).
        $encoding = json_decode($this->request($client, 'GET', "/api/missions/{$mission->getId()}/encoding", $token)->getContent(), true);
        self::assertSame($snapshotLabel, $encoding['interventions'][0]['label']);
        self::assertSame($type->getId(), $encoding['interventions'][0]['interventionType']['id']);

        // Le dialogue d'édition renvoie le type courant : ce n'est pas un changement de type.
        $response = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firmB->getId(),
        ]);
        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), $response->getContent());

        // Choisir un AUTRE type inactif reste refusé.
        $response = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$id}", $token, [
            'interventionTypeId' => $otherInactive->getId(),
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());

        // Une nouvelle ligne sur le type désactivé reste refusée, même sur une mission qui l'a déjà.
        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firmA->getId(),
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());

        $this->em->clear();
        $intervention = $this->em->find(MissionIntervention::class, $id);
        self::assertSame($type->getId(), $intervention->getInterventionType()?->getId());
        self::assertSame($firmB->getId(), $intervention->getPrimaryFirm()?->getId());
        self::assertSame($snapshotLabel, $intervention->getLabel());
    }

    public function test_manager_offering_created_on_inactive_type_stays_unavailable_for_new_encodings(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType(false);
        $firm = $this->makeFirm();
        $managerToken = $this->managerToken($client);

        // Exception administrative conservée : le manager peut préparer la prestation.
        $response = $this->request($client, 'POST', "/api/firms/{$firm->getId()}/service-offerings", $managerToken, [
            'interventionTypeId' => $type->getId(),
        ]);
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), $response->getContent());
        $offering = json_decode($response->getContent(), true);
        $this->createdIds['offerings'][] = $offering['id'];
        self::assertTrue($offering['active']);
        self::assertFalse($offering['interventionType']['active'], 'statut global exposé distinctement');

        // Elle ne rouvre pas l'intervention : ni catalogue, ni création directe par API.
        self::assertNotContains($type->getId(), $this->catalogTypeIds($client, $mission, $token));
        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firm->getId(),
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), $response->getContent());
        self::assertSame('INTERVENTION_TYPE_INACTIVE', json_decode($response->getContent(), true)['error']['code']);

        $this->em->clear();
        self::assertFalse($this->em->find(InterventionType::class, $type->getId())->isActive());
    }

    public function test_manager_resolving_request_to_inactive_offering_reactivates_nothing(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $type = $this->makeType();
        $firm = $this->makeFirm();
        $offering = $this->makeOffering($firm, $type, false);
        $offering->setActive(false);
        $offering->setFeeApplicable(true);
        $this->em->flush();
        $managerToken = $this->managerToken($client);

        $created = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/intervention-type-requests", $token, [
            'label' => 'Demande D-170', 'proposedFirmName' => 'Firme proposée (test D-170)',
        ]);
        $requestId = json_decode($created->getContent(), true)['id'];
        $this->createdIds['requests'][] = $requestId;

        // Résolution explicite vers la prestation désactivée : acceptée, sans décision de prestation.
        $resolve = $this->request($client, 'POST', "/api/intervention-type-requests/{$requestId}/resolve", $managerToken, [
            'interventionTypeId' => $type->getId(), 'firmId' => $firm->getId(),
        ]);
        self::assertSame(Response::HTTP_OK, $resolve->getStatusCode(), $resolve->getContent());
        $body = json_decode($resolve->getContent(), true);
        self::assertFalse($body['createdOffering']);
        $lineId = $body['missionInterventionId'];

        $this->em->clear();
        $offerings = $this->em->getRepository(FirmServiceOffering::class)->findBy(['firm' => $firm->getId(), 'interventionType' => $type->getId()]);
        self::assertCount(1, $offerings, 'aucune prestation dupliquée');
        self::assertFalse($offerings[0]->isActive(), 'la prestation reste désactivée');
        self::assertTrue($offerings[0]->isFeeApplicable(), 'politique tarifaire inchangée');
        self::assertTrue($this->em->find(InterventionType::class, $type->getId())->isActive());
        self::assertCount(0, $this->em->getRepository(\App\Entity\PricingRule::class)->findBy(['firm' => $firm->getId()]), 'aucune règle tarifaire créée');

        // La ligne résolue reste modifiable dans ses droits existants…
        $response = $this->request($client, 'PATCH', "/api/missions/{$mission->getId()}/interventions/{$lineId}", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firm->getId(),
        ]);
        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), $response->getContent());

        // …mais l'instrumentiste ne peut pas s'en servir pour encoder de nouvelles lignes.
        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/interventions", $token, [
            'interventionTypeId' => $type->getId(), 'primaryFirmId' => $firm->getId(),
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), $response->getContent());
        self::assertSame('FIRM_SERVICE_OFFERING_INACTIVE', json_decode($response->getContent(), true)['error']['code']);

        // Une intervention GLOBALEMENT inactive reste refusée à la résolution, et le reste.
        $this->request($client, 'POST', "/api/intervention-types/{$type->getId()}/deactivate", $managerToken);
        $second = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/intervention-type-requests", $token, [
            'label' => 'Demande D-170 bis', 'proposedFirmName' => 'Firme proposée (test D-170)',
        ]);
        $secondId = json_decode($second->getContent(), true)['id'];
        $this->createdIds['requests'][] = $secondId;
        $resolve = $this->request($client, 'POST', "/api/intervention-type-requests/{$secondId}/resolve", $managerToken, [
            'interventionTypeId' => $type->getId(), 'firmId' => $firm->getId(),
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resolve->getStatusCode(), $resolve->getContent());
        self::assertSame('INTERVENTION_TYPE_INACTIVE', json_decode($resolve->getContent(), true)['error']['code']);
        $this->em->clear();
        self::assertFalse($this->em->find(InterventionType::class, $type->getId())->isActive());
        self::assertSame(InterventionTypeRequest::STATUS_PENDING, $this->em->find(InterventionTypeRequest::class, $secondId)->getStatus());
    }

    // ── Demande de nouveau type (Lot 5, D-068) ─────────────────────────

    public function test_instrumentist_can_submit_intervention_type_request(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/intervention-type-requests", $token, ['proposedFirmName' => 'Firme proposée (test D-146)', 
            'label' => 'Prothèse épaule inversée',
            'suggestedCode' => 'PTE-INV',
            'comment' => 'Pas encore dans le catalogue',
        ]);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), $response->getContent());
        $id = json_decode($response->getContent(), true)['id'];
        $this->createdIds['requests'][] = $id;

        $req = $this->em->find(InterventionTypeRequest::class, $id);
        self::assertSame(InterventionTypeRequest::STATUS_PENDING, $req->getStatus());

        // Apparaît dans la réponse d'encodage (mission-level, pas rattachée à une intervention).
        $encoding = $this->request($client, 'GET', "/api/missions/{$mission->getId()}/encoding", $token);
        $body = json_decode($encoding->getContent(), true);
        self::assertCount(1, $body['interventionTypeRequests']);
        self::assertSame('Prothèse épaule inversée', $body['interventionTypeRequests'][0]['label']);
    }

    /**
     * Follow-up D-093 (lot notifications catalogue) — la création d'une
     * InterventionTypeRequest doit annoncer aux managers qu'une proposition attend leur
     * traitement, jamais à l'instrumentiste lui-même (il vient de la créer).
     */
    public function test_creating_a_request_dispatches_catalogue_request_created_message(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();
        $client->disableReboot();

        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        $transport->reset();

        $response = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/intervention-type-requests", $token, ['proposedFirmName' => 'Firme proposée (test D-146)', 
            'label' => 'Arthroplastie de hanche',
        ]);
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), $response->getContent());
        $requestId = json_decode($response->getContent(), true)['id'];
        $this->createdIds['requests'][] = $requestId;

        $sent = array_values(array_filter($transport->getSent(), static fn ($e) => $e->getMessage() instanceof CatalogueRequestCreatedMessage));
        self::assertCount(1, $sent);
        /** @var CatalogueRequestCreatedMessage $message */
        $message = $sent[0]->getMessage();
        self::assertSame('INTERVENTION_TYPE', $message->kind->value);
        self::assertSame($requestId, $message->requestId);
        self::assertSame('Arthroplastie de hanche', $message->label);
        self::assertSame($mission->getId(), $message->missionId);
    }

    public function test_manager_resolving_request_creates_the_real_intervention(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();

        $created = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/intervention-type-requests", $token, ['proposedFirmName' => 'Firme proposée (test D-146)', 
            'label' => 'Ligamentoplastie', 'suggestedCode' => 'LIG',
        ]);
        $requestId = json_decode($created->getContent(), true)['id'];
        $this->createdIds['requests'][] = $requestId;

        $manager = $this->createUser('ROLE_MANAGER');
        $managerToken = $this->login($client, $manager);
        $type = $this->makeType();
        $firm = $this->makeFirm();

        $resolve = $this->request($client, 'POST', "/api/intervention-type-requests/{$requestId}/resolve", $managerToken, ['offeringDecision' => 'LEAVE_UNCONFIGURED', 
            'interventionTypeId' => $type->getId(),
            'firmId' => $firm->getId(),
        ]);

        // EPIC Revue instrumentiste, Lot 3, commit 5 — nouveau contrat de réponse
        // (requestId/draftId/missionInterventionId/status/draftStatus/orderIndex),
        // resolve() passe désormais par MissionInterventionDraftService.
        self::assertSame(Response::HTTP_OK, $resolve->getStatusCode(), $resolve->getContent());
        $body = json_decode($resolve->getContent(), true);
        self::assertSame($requestId, $body['requestId']);
        self::assertSame('RESOLVED', $body['status']);
        self::assertSame('CONVERTED', $body['draftStatus']);
        $interventionId = $body['missionInterventionId'];

        $this->em->clear();
        $intervention = $this->em->find(MissionIntervention::class, $interventionId);
        self::assertNotNull($intervention);
        self::assertSame($mission->getId(), $intervention->getMission()->getId());
        self::assertSame($type->getId(), $intervention->getInterventionType()?->getId());
        self::assertSame($firm->getId(), $intervention->getPrimaryFirm()?->getId());

        $req = $this->em->find(InterventionTypeRequest::class, $requestId);
        self::assertSame($body['draftId'], $req->getDraft()->getId());
        self::assertSame($intervention->getId(), $req->getDraft()->getResolvedMissionIntervention()?->getId());
    }

    public function test_manager_can_ignore_a_request(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();

        $created = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/intervention-type-requests", $token, ['proposedFirmName' => 'Firme proposée (test D-146)', 
            'label' => 'Demande à ignorer',
        ]);
        $requestId = json_decode($created->getContent(), true)['id'];
        $this->createdIds['requests'][] = $requestId;

        $manager = $this->createUser('ROLE_MANAGER');
        $managerToken = $this->login($client, $manager);

        $response = $this->request($client, 'POST', "/api/intervention-type-requests/{$requestId}/ignore", $managerToken, [
            'reason' => 'DUPLICATE',
            'comment' => 'Demande en doublon.',
        ]);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame('IGNORED', $body['status']);
        // EPIC Revue instrumentiste, Lot 3, commit 6 — sans matériel et sans stratégie
        // fournie, ignore() applique implicitement KEEP_AS_HISTORY sur le draft.
        self::assertSame('KEPT_AS_HISTORY', $body['draftStatus']);
        self::assertNull($body['missionInterventionId']);
    }

    public function test_instrumentist_cannot_resolve_or_list_requests(): void
    {
        [$client, $mission, $token] = $this->bootMissionScenario();

        $created = $this->request($client, 'POST', "/api/missions/{$mission->getId()}/intervention-type-requests", $token, ['proposedFirmName' => 'Firme proposée (test D-146)', 
            'label' => 'Demande',
        ]);
        $requestId = json_decode($created->getContent(), true)['id'];
        $this->createdIds['requests'][] = $requestId;

        self::assertSame(Response::HTTP_FORBIDDEN, $this->request($client, 'GET', '/api/intervention-type-requests', $token)->getStatusCode());
        self::assertSame(
            Response::HTTP_FORBIDDEN,
            $this->request($client, 'POST', "/api/intervention-type-requests/{$requestId}/resolve", $token, ['newFirmName' => 'Firme D-146 ' . bin2hex(random_bytes(4)), 'offeringDecision' => 'LEAVE_UNCONFIGURED', 'interventionTypeId' => 1])->getStatusCode()
        );
    }

    // ── Historical legacy row (mission #529) ───────────────────────────

    public function test_pre_lot5_legacy_row_is_untouched_and_has_no_type(): void
    {
        $this->boot();
        $legacy = $this->em->getRepository(MissionIntervention::class)->findOneBy(['code' => 'LCA']);

        if ($legacy === null) {
            self::markTestSkipped('Ligne historique mission #529 absente de cet environnement de test.');
        }

        self::assertSame('csd', $legacy->getLabel());
        self::assertNull($legacy->getInterventionType(), 'la ligne pré-Lot 5 non mappée reste sans type — aucun backfill silencieux.');
        self::assertNull($legacy->getPrimaryFirm());
    }
}
