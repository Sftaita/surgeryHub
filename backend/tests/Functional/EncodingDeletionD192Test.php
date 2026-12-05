<?php

namespace App\Tests\Functional;

use App\Entity\FinancialCalculation;
use App\Entity\Firm;
use App\Entity\FirmServiceOffering;
use App\Entity\Hospital;
use App\Entity\InstrumentistRate;
use App\Entity\InterventionType;
use App\Entity\MaterialItem;
use App\Entity\MaterialItemRequest;
use App\Entity\MaterialLine;
use App\Entity\Mission;
use App\Entity\MissionExecution;
use App\Entity\MissionIntervention;
use App\Entity\PricingRule;
use App\Entity\User;
use App\Enum\FinancialCalculationStatus;
use App\Enum\InstrumentistRateType;
use App\Enum\MaterialBillingStatus;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\PricingRuleType;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * D-192 — incident #1151 (2026-12-04, issue #96) : supprimer une intervention qui porte du
 * matériel, ou qui figure dans un calcul financier obsolète, répondait 500 (MySQL 1451 :
 * material_line puis financial_calculation_line). Ces tests rejouent le workflow réel par l'API
 * (encodage, soumission, validation, calcul, approbation, réouverture, suppression, revalidation,
 * recalcul) avec des données fictives, pour chaque rôle autorisé, et vérifient que l'historique
 * financier est conservé tel quel.
 */
final class EncodingDeletionD192Test extends WebTestCase
{
    private const PASSWORD = 'D192Suppr1!';
    private const ORIGIN = 'http://127.0.0.1:5181';
    private const INTERVENTION_FEE = '191.00';
    private const MATERIAL_FEE = '100.00';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var array<string, list<int>> */
    private array $created = ['missions' => [], 'users' => [], 'sites' => [], 'firms' => [], 'items' => [], 'types' => [], 'offerings' => [], 'rules' => [], 'rates' => []];
    private ?string $tempTable = null;

    // Catalogue fictif de chaque test.
    private int $firmId;
    private int $typeId;
    private int $itemId;
    private User $instrumentist;
    private User $manager;
    private User $surgeon;

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->catalogue();
    }

    protected function tearDown(): void
    {
        $c = $this->em->getConnection();
        if ($c->isTransactionActive()) {
            $c->rollBack();
        }
        if ($this->tempTable !== null) {
            $c->executeStatement('DROP TABLE IF EXISTS ' . $this->tempTable);
        }
        $m = implode(',', array_map('intval', $this->created['missions'])) ?: '0';
        $u = implode(',', array_map('intval', $this->created['users'])) ?: '0';
        foreach ([
            "DELETE FROM notification_dispatch WHERE recipient_user_id IN ($u) OR mission_id IN ($m)",
            "DELETE FROM notification_event WHERE user_id IN ($u) OR mission_id IN ($m)",
            "DELETE FROM outbound_notification WHERE recipient_user_id IN ($u) OR mission_id IN ($m)",
            "DELETE FROM mission_encoding_comment WHERE mission_id IN ($m)",
            "DELETE FROM audit_event WHERE mission_id IN ($m)",
            "DELETE fil FROM firm_invoice_line fil WHERE fil.mission_id IN ($m)",
            "DELETE l FROM financial_calculation_line l JOIN financial_calculation f ON f.id = l.financial_calculation_id WHERE f.mission_id IN ($m)",
            "UPDATE financial_calculation SET superseded_by_calculation_id = NULL WHERE mission_id IN ($m)",
            "DELETE FROM financial_calculation WHERE mission_id IN ($m)",
            "DELETE FROM material_item_request WHERE mission_id IN ($m)",
            "DELETE FROM material_line WHERE mission_id IN ($m)",
            "DELETE FROM mission_intervention WHERE mission_id IN ($m)",
            "DELETE FROM mission_execution WHERE mission_id IN ($m)",
            "DELETE FROM mission_assignment WHERE mission_id IN ($m)",
            "DELETE FROM mission WHERE id IN ($m)",
        ] as $sql) {
            $c->executeStatement($sql);
        }
        foreach ($this->created['firms'] as $firmId) {
            $c->executeStatement('DELETE FROM firm_invoice WHERE firm_id = ?', [$firmId]);
        }
        foreach (['rules' => 'pricing_rule', 'rates' => 'instrumentist_rate', 'offerings' => 'firm_service_offering', 'items' => 'material_item', 'types' => 'intervention_type', 'firms' => 'firm', 'sites' => 'hospital'] as $k => $table) {
            foreach ($this->created[$k] as $id) {
                $c->executeStatement("DELETE FROM $table WHERE id = ?", [$id]);
            }
        }
        $c->executeStatement("DELETE FROM refresh_tokens WHERE username IN (SELECT email FROM user WHERE id IN ($u))");
        $c->executeStatement("DELETE FROM user WHERE id IN ($u)");
        parent::tearDown();
    }

    // ── Données fictives ──────────────────────────────────────────────────────

    private function user(string $role, string $firstname): User
    {
        $u = (new User())->setEmail('d192-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true)
            ->setFirstname($firstname)->setLastname('Fictif');
        $u->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($u, self::PASSWORD));
        $this->em->persist($u);
        $this->em->flush();
        $this->created['users'][] = $u->getId();
        return $u;
    }

    /** PTG × Smith & Nephew fictifs (délégué non pertinent, comme l'offre #17), prothèse facturable, taux instrumentiste. */
    private function catalogue(): void
    {
        $this->instrumentist = $this->user('ROLE_INSTRUMENTIST', 'Diane');
        $this->manager = $this->user('ROLE_MANAGER', 'Manager');
        $this->surgeon = $this->user('ROLE_SURGEON', 'Chirurgien');
        $firm = (new Firm())->setName('Smith & Nephew D192 ' . bin2hex(random_bytes(3)));
        $type = (new InterventionType())->setCode('PTG-' . bin2hex(random_bytes(3)))->setLabel('Prothèse totale de genou')->setActive(true);
        $item = (new MaterialItem())->setFirm($firm)->setReferenceCode('D192-' . bin2hex(random_bytes(3)))->setLabel('Prothèse de genou fictive')->setUnit('u')
            ->setBillingStatus(MaterialBillingStatus::BILLABLE);
        $offering = (new FirmServiceOffering())->setFirm($firm)->setInterventionType($type)->setActive(true)->setRepresentativePresenceRelevant(false);
        $fee = (new PricingRule())->setFirm($firm)->setRuleType(PricingRuleType::INTERVENTION_FEE)->setInterventionType($type)->setUnitPrice(self::INTERVENTION_FEE);
        $materialFee = (new PricingRule())->setFirm($firm)->setRuleType(PricingRuleType::MATERIAL_FEE)->setMaterialItem($item)->setUnitPrice(self::MATERIAL_FEE);
        $rate = (new InstrumentistRate())->setInstrumentist($this->instrumentist)->setRateType(InstrumentistRateType::HOURLY_RATE)->setAmount('65.00')
            ->setCurrency('EUR')->setValidFrom(new \DateTimeImmutable('2020-01-01'));
        foreach ([$firm, $type, $item, $offering, $fee, $materialFee, $rate] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();
        $this->firmId = $firm->getId();
        $this->typeId = $type->getId();
        $this->itemId = $item->getId();
        $this->created['firms'][] = $firm->getId();
        $this->created['types'][] = $type->getId();
        $this->created['items'][] = $item->getId();
        $this->created['offerings'][] = $offering->getId();
        $this->created['rules'][] = $fee->getId();
        $this->created['rules'][] = $materialFee->getId();
        $this->created['rates'][] = $rate->getId();
    }

    /** Mission du 30/11 fictive, encodage ouvert, heures réelles saisies (un site par mission : jamais une prestation multi-salles). */
    private function mission(): int
    {
        $site = (new Hospital())->setName('D192-' . bin2hex(random_bytes(4)));
        $this->em->persist($site);
        $start = (new \DateTimeImmutable('-4 days'))->setTime(8, 0);
        $m = (new Mission())->setType(MissionType::BLOCK)->setSite($site)
            ->setSurgeon($this->em->find(User::class, $this->surgeon->getId()))->setCreatedBy($this->em->find(User::class, $this->manager->getId()))
            ->setInstrumentist($this->em->find(User::class, $this->instrumentist->getId()))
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

    private function token(User $user): string
    {
        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $user->getEmail(), 'password' => self::PASSWORD]));
        return json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
    }

    private function send(string $token, string $method, string $uri, ?array $body = null, ?int $ifMatch = null): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ORIGIN' => self::ORIGIN];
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

    private function code(Response $r): ?string
    {
        return (json_decode((string) $r->getContent(), true) ?? [])['error']['code'] ?? null;
    }

    /**
     * L'encodage de #1151 : la PTG de Diane avec sa prothèse, puis le doublon PTG ajouté le 03/12
     * avec sa propre prothèse.
     *
     * @return array{original: int, duplicate: int, originalLine: array, duplicateLine: array}
     */
    private function encode1151(int $missionId): array
    {
        $t = $this->token($this->instrumentist);
        $intervention = fn () => $this->ok($this->send($t, 'POST', "/api/missions/$missionId/interventions",
            ['interventionTypeId' => $this->typeId, 'primaryFirmId' => $this->firmId, 'orderIndex' => 0]), 201, 'intervention')['id'];
        $line = fn (int $iv) => $this->ok($this->send($t, 'POST', "/api/missions/$missionId/material-lines",
            ['itemId' => $this->itemId, 'missionInterventionId' => $iv, 'quantity' => '1']), 201, 'matériel');
        $original = $intervention();
        $originalLine = $line($original);
        $duplicate = $intervention();
        $duplicateLine = $line($duplicate);
        return ['original' => $original, 'duplicate' => $duplicate, 'originalLine' => $originalLine, 'duplicateLine' => $duplicateLine];
    }

    /** Soumission, validation, calcul (réel) et, au besoin, approbation puis réouverture — le parcours du 03/12. */
    private function settle(int $missionId, bool $approve = true, bool $reopen = true): int
    {
        $ti = $this->token($this->instrumentist);
        $tm = $this->token($this->manager);
        $this->ok($this->send($ti, 'POST', "/api/missions/$missionId/encoding/complete", []), 200, 'soumission');
        $this->ok($this->send($tm, 'POST', "/api/missions/$missionId/encoding/validate", []), 200, 'validation');
        $calc = $this->ok($this->send($tm, 'POST', "/api/missions/$missionId/financial-calculations"), 201, 'calcul');
        if ($approve) {
            $this->ok($this->send($tm, 'POST', "/api/financial-calculations/{$calc['id']}/approve"), 200, 'approbation');
        }
        if ($reopen) {
            $this->ok($this->send($tm, 'POST', "/api/missions/$missionId/encoding/reopen", ['comment' => 'Correction du doublon PTG (test D-192)']), 200, 'réouverture');
        }
        return (int) $calc['id'];
    }

    /** @return list<array<string,mixed>> */
    private function calcLines(int $calcId): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, line_type, mission_intervention_id, material_line_id, source_mission_intervention_id, source_material_line_id,
                    description_snapshot, quantity, unit_amount, gross_amount, adjustment_amount, total_amount, currency, effective_at, snapshot
             FROM financial_calculation_line WHERE financial_calculation_id = ? ORDER BY id', [$calcId]);
    }

    private function exists(string $table, int $id): bool
    {
        return (bool) $this->em->getConnection()->fetchOne("SELECT 1 FROM $table WHERE id = ?", [$id]);
    }

    /** @return array<string,mixed>|null le payload du dernier événement d'activité de suppression */
    private function removalEvent(string $type, int $missionId): ?array
    {
        $payload = $this->em->getConnection()->fetchOne(
            'SELECT payload FROM activity_event WHERE event_type = ? AND mission_id = ? ORDER BY id DESC LIMIT 1', [$type, $missionId]);
        return $payload === false ? null : json_decode((string) $payload, true);
    }

    /** @return iterable<string, array{string}> */
    public static function editors(): iterable
    {
        yield 'instrumentiste' => ['ROLE_INSTRUMENTIST'];
        yield 'manager' => ['ROLE_MANAGER'];
        yield 'administrateur' => ['ROLE_ADMIN'];
    }

    private function actorToken(string $role): string
    {
        return $this->token(match ($role) {
            'ROLE_INSTRUMENTIST' => $this->instrumentist,
            'ROLE_MANAGER' => $this->manager,
            default => $this->user($role, 'Administrateur'),
        });
    }

    // ── Sans calcul financier ─────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('editors')]
    public function test_each_editor_deletes_an_empty_intervention_and_an_intervention_with_its_material(string $role): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $t = $this->actorToken($role);
        $empty = $this->ok($this->send($t, 'POST', "/api/missions/$id/interventions", ['interventionTypeId' => $this->typeId, 'primaryFirmId' => $this->firmId, 'orderIndex' => 0]), 201, 'vide')['id'];

        $this->ok($this->send($t, 'DELETE', "/api/missions/$id/interventions/$empty", ifMatch: 1), 204, 'intervention vide');

        // Avant D-192 : 500 (FK material_line). Maintenant : l'intervention ET sa prothèse.
        $r = $this->send($t, 'DELETE', "/api/missions/$id/interventions/{$e['duplicate']}", ifMatch: 1);
        $this->ok($r, 204, 'intervention avec matériel');
        self::assertSame(self::ORIGIN, $r->headers->get('Access-Control-Allow-Origin'));
        self::assertFalse($this->exists('mission_intervention', $e['duplicate']));
        self::assertFalse($this->exists('material_line', $e['duplicateLine']['id']), 'son matériel supprimé avec elle');
        self::assertTrue($this->exists('mission_intervention', $e['original']), 'rien d\'autre');
        self::assertTrue($this->exists('material_line', $e['originalLine']['id']));

        $event = $this->removalEvent('MISSION_INTERVENTION_REMOVED', $id);
        self::assertSame($e['duplicate'], $event['entityId']);
        self::assertSame('INTERVENTION_DELETED', $event['deletion']['reason']);
        self::assertSame($e['duplicate'], $event['deletion']['intervention']['id']);
        self::assertSame($e['duplicateLine']['id'], $event['deletion']['materialLinesDeleted'][0]['id'], 'snapshot du matériel supprimé avec elle');
        self::assertSame([], $event['deletion']['financialReferences']);
        $lineEvent = $this->removalEvent('MISSION_MATERIAL_LINE_REMOVED', $id);
        self::assertSame($e['duplicate'], $lineEvent['deletion']['deletedWithInterventionId']);

        // Ligne de matériel seule.
        $this->ok($this->send($t, 'DELETE', "/api/missions/$id/material-lines/{$e['originalLine']['id']}", ifMatch: $e['originalLine']['version']), 204, 'matériel seul');
        self::assertFalse($this->exists('material_line', $e['originalLine']['id']));
        self::assertTrue($this->exists('mission_intervention', $e['original']));
    }

    // ── Le scénario exact de #1151 ────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('editors')]
    public function test_1151_duplicate_with_material_is_deleted_after_approval_and_reopening_and_history_is_kept(string $role): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $calcId = $this->settle($id); // APPROVED puis réouverture → obsolète (comme le calcul #94)
        $before = $this->calcLines($calcId);
        $tm = $this->token($this->manager);
        $statsBefore = $this->stats($tm);

        $t = $this->actorToken($role);
        $this->ok($this->send($t, 'DELETE', "/api/missions/$id/interventions/{$e['duplicate']}", ifMatch: 1), 204, 'doublon PTG + prothèse');

        self::assertFalse($this->exists('mission_intervention', $e['duplicate']));
        self::assertFalse($this->exists('material_line', $e['duplicateLine']['id']));

        // Historique financier intact : mêmes lignes, mêmes montants, même snapshot ; seule la
        // référence de navigation est libérée, l'identifiant d'origine conservé.
        $after = $this->calcLines($calcId);
        self::assertCount(count($before), $after, 'aucune ligne historique supprimée');
        foreach ($before as $i => $line) {
            $now = $after[$i];
            foreach (['id', 'line_type', 'description_snapshot', 'quantity', 'unit_amount', 'gross_amount', 'adjustment_amount', 'total_amount', 'currency', 'effective_at', 'source_mission_intervention_id', 'source_material_line_id'] as $col) {
                self::assertSame($line[$col], $now[$col], "ligne {$line['id']} : $col inchangé");
            }
            self::assertSame(json_decode($line['snapshot'], true), json_decode($now['snapshot'], true), "ligne {$line['id']} : snapshot inchangé");
            $deletedSource = (int) $line['source_mission_intervention_id'] === $e['duplicate'] || (int) $line['source_material_line_id'] === $e['duplicateLine']['id'];
            if ($deletedSource) {
                self::assertNull($now['mission_intervention_id']);
                self::assertNull($now['material_line_id']);
            } else {
                self::assertSame($line['mission_intervention_id'], $now['mission_intervention_id']);
                self::assertSame($line['material_line_id'], $now['material_line_id']);
            }
        }
        $deletedLines = array_filter($after, fn ($l) => (int) $l['source_mission_intervention_id'] === $e['duplicate'] || (int) $l['source_material_line_id'] === $e['duplicateLine']['id']);
        self::assertSame(['FIRM_INTERVENTION_FEE' => self::INTERVENTION_FEE, 'FIRM_MATERIAL_FEE' => self::MATERIAL_FEE],
            array_column($deletedLines, 'total_amount', 'line_type'), 'forfait du doublon (191 €) et sa prothèse conservés dans l\'historique');

        $this->em->clear();
        $calc = $this->em->find(FinancialCalculation::class, $calcId);
        self::assertSame(FinancialCalculationStatus::APPROVED, $calc->getStatus(), 'statut historique inchangé');
        self::assertTrue($calc->isObsolete());

        // L'API d'historique sert la ligne, son identifiant d'origine et « source supprimée ».
        $served = $this->ok($this->send($tm, 'GET', "/api/financial-calculations/$calcId"), 200, 'calcul historique');
        $servedDeleted = array_values(array_filter($served['lines'], fn ($l) => $l['sourceDeleted']));
        self::assertCount(2, $servedDeleted);
        self::assertSame($e['duplicate'], $servedDeleted[0]['sourceMissionInterventionId']);

        // Statistiques : aucun montant historique ne disparaît.
        self::assertSame($statsBefore, $this->stats($tm), 'statistiques identiques avant / après suppression');

        // Audit consultable après la disparition de l'entité.
        $event = $this->removalEvent('MISSION_INTERVENTION_REMOVED', $id);
        self::assertSame($e['duplicate'], $event['deletion']['intervention']['id']);
        self::assertEqualsCanonicalizing(['FIRM_INTERVENTION_FEE', 'FIRM_MATERIAL_FEE'], array_column($event['deletion']['financialReferences'], 'lineType'));
        self::assertSame($calcId, $event['deletion']['financialReferences'][0]['financialCalculationId']);

        // Revalidation et recalcul : le nouveau calcul exclut le doublon, l'ancien est remplacé.
        $ti = $this->token($this->instrumentist);
        $this->ok($this->send($ti, 'POST', "/api/missions/$id/encoding/complete", []), 200, 'resoumission');
        $this->ok($this->send($tm, 'POST', "/api/missions/$id/encoding/validate", []), 200, 'revalidation');
        $new = $this->ok($this->send($tm, 'POST', "/api/financial-calculations/$calcId/recalculate"), 201, 'recalcul');
        $newLines = $this->calcLines((int) $new['id']);
        self::assertSame([$e['original']], array_values(array_unique(array_filter(array_map(fn ($l) => $l['mission_intervention_id'] !== null ? (int) $l['mission_intervention_id'] : null, $newLines)))));
        self::assertSame(1, count(array_filter($newLines, fn ($l) => $l['line_type'] === 'FIRM_INTERVENTION_FEE')), 'un seul forfait PTG');
        self::assertSame(1, count(array_filter($newLines, fn ($l) => $l['line_type'] === 'FIRM_MATERIAL_FEE')), 'une seule prothèse');
        $this->em->clear();
        self::assertSame(FinancialCalculationStatus::SUPERSEDED, $this->em->find(FinancialCalculation::class, $calcId)->getStatus());
        self::assertCount(count($before), $this->calcLines($calcId), 'l\'ancien calcul garde toutes ses lignes');
    }

    /** @return array{interventions: array, materials: array} */
    private function stats(string $token): array
    {
        $q = '?surgeonId=' . $this->surgeon->getId();
        $iv = $this->ok($this->send($token, 'GET', '/api/financial-statistics/by-intervention' . $q), 200, 'stats interventions');
        $mat = $this->ok($this->send($token, 'GET', '/api/financial-statistics/top-materials' . $q), 200, 'stats matériel');
        return ['interventions' => $iv['items'] ?? $iv, 'materials' => $mat['items'] ?? $mat];
    }

    public function test_a_material_line_in_an_obsolete_calculation_is_deleted_and_its_line_kept(): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $calcId = $this->settle($id);
        $t = $this->token($this->manager);
        $this->ok($this->send($t, 'DELETE', "/api/missions/$id/material-lines/{$e['duplicateLine']['id']}", ifMatch: $e['duplicateLine']['version']), 204, 'matériel');
        $line = array_values(array_filter($this->calcLines($calcId), fn ($l) => (int) $l['source_material_line_id'] === $e['duplicateLine']['id']))[0];
        self::assertNull($line['material_line_id']);
        self::assertSame(self::MATERIAL_FEE, $line['total_amount']);
        self::assertTrue($this->exists('mission_intervention', $e['duplicate']), 'l\'intervention reste');
    }

    public function test_provisional_calculation_is_invalidated_and_superseded_calculation_is_kept(): void
    {
        // Calcul provisoire (CALCULATED) remplacé par un recalcul (SUPERSEDED), puis réouverture.
        $id = $this->mission();
        $e = $this->encode1151($id);
        $tm = $this->token($this->manager);
        $first = $this->settle($id, approve: false, reopen: false);
        $second = (int) $this->ok($this->send($tm, 'POST', "/api/financial-calculations/$first/recalculate"), 201, 'recalcul')['id'];
        $this->ok($this->send($tm, 'POST', "/api/missions/$id/encoding/reopen", ['comment' => 'Correction (test D-192)']), 200, 'réouverture');
        // Calcul provisoire jamais invalidé (réouverture antérieure à D-148) : simulé.
        $this->em->getConnection()->executeStatement('UPDATE financial_calculation SET encoding_reopened_at = NULL WHERE id = ?', [$second]);

        $this->ok($this->send($tm, 'DELETE', "/api/missions/$id/interventions/{$e['duplicate']}", ifMatch: 1), 204, 'suppression');
        $this->em->clear();
        self::assertSame(FinancialCalculationStatus::SUPERSEDED, $this->em->find(FinancialCalculation::class, $first)->getStatus());
        $provisional = $this->em->find(FinancialCalculation::class, $second);
        self::assertSame(FinancialCalculationStatus::CALCULATED, $provisional->getStatus());
        self::assertTrue($provisional->isObsolete(), 'le calcul provisoire est invalidé : plus jamais approuvable');
        $approve = $this->send($tm, 'POST', "/api/financial-calculations/$second/approve");
        self::assertGreaterThanOrEqual(400, $approve->getStatusCode(), (string) $approve->getContent());
        foreach ([$first, $second] as $calcId) {
            $kept = array_filter($this->calcLines($calcId), fn ($l) => (int) $l['source_mission_intervention_id'] === $e['duplicate']);
            self::assertCount(1, $kept, "calcul #$calcId : forfait du doublon conservé");
            self::assertNull(array_values($kept)[0]['mission_intervention_id']);
        }
        $event = $this->removalEvent('MISSION_INTERVENTION_REMOVED', $id);
        self::assertSame([$second], $event['deletion']['invalidatedFinancialCalculationIds']);
    }

    // ── Refus métier : 409 explicite, rien supprimé ───────────────────────────

    private function assertRefused(Response $r, string $code, int $missionId, array $e): void
    {
        self::assertSame(409, $r->getStatusCode(), (string) $r->getContent());
        self::assertSame($code, $this->code($r));
        self::assertNotEmpty(json_decode((string) $r->getContent(), true)['error']['message']);
        self::assertSame(self::ORIGIN, $r->headers->get('Access-Control-Allow-Origin'), 'refus lisible par le navigateur');
        self::assertTrue($this->exists('mission_intervention', $e['duplicate']), 'intervention conservée');
        self::assertTrue($this->exists('material_line', $e['duplicateLine']['id']), 'matériel conservé');
        self::assertNull($this->removalEvent('MISSION_INTERVENTION_REMOVED', $missionId), 'aucune trace de suppression');
    }

    public function test_locked_calculation_refuses_reopening_and_deletion(): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $calcId = $this->settle($id, reopen: false);
        $tm = $this->token($this->manager);
        $this->ok($this->send($tm, 'POST', "/api/financial-calculations/$calcId/lock"), 200, 'verrouillage');
        self::assertGreaterThanOrEqual(400, $this->send($tm, 'POST', "/api/missions/$id/encoding/reopen", ['comment' => 'x'])->getStatusCode(), 'réouverture refusée');
        $r = $this->send($tm, 'DELETE', "/api/missions/$id/interventions/{$e['duplicate']}", ifMatch: 1);
        self::assertContains($r->getStatusCode(), [403, 409], (string) $r->getContent());
        self::assertTrue($this->exists('mission_intervention', $e['duplicate']));
        self::assertTrue($this->exists('material_line', $e['duplicateLine']['id']));
    }

    public function test_any_locked_or_still_active_calculation_refuses_the_deletion(): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $calcId = $this->settle($id);
        $tm = $this->token($this->manager);
        $c = $this->em->getConnection();

        foreach ([
            'ENCODING_DELETION_FINANCIAL_ACTIVE' => 'UPDATE financial_calculation SET encoding_reopened_at = NULL WHERE id = ?',
            'ENCODING_DELETION_FINANCIAL_LOCKED' => "UPDATE financial_calculation SET status = 'LOCKED', locked_at = NOW() WHERE id = ?",
        ] as $expected => $sql) {
            // État hérité simulé : calcul approuvé jamais invalidé, puis verrouillé.
            $c->executeStatement($sql, [$calcId]);

            // 1re ligne de défense, existante : l'API refuse toute correction directe (voter).
            $r = $this->send($tm, 'DELETE', "/api/missions/$id/interventions/{$e['duplicate']}", ifMatch: 1);
            self::assertContains($r->getStatusCode(), [403, 409], (string) $r->getContent());

            // 2e ligne de défense (D-192) : le service lui-même refuse, avec un code stable, sans rien écrire.
            $this->em->clear();
            $service = static::getContainer()->get(\App\Service\EncodingDeletionService::class);
            $c->beginTransaction();
            try {
                $service->deleteIntervention($this->em->find(MissionIntervention::class, $e['duplicate']));
                self::fail('suppression acceptée malgré ' . $expected);
            } catch (\App\Exception\EncodingDeletionException $ex) {
                self::assertSame($expected, $ex->getErrorCode());
                self::assertSame($calcId, $ex->getExtra()['financialCalculationId']);
            } finally {
                $c->rollBack();
            }
            self::assertTrue($this->exists('mission_intervention', $e['duplicate']));
            self::assertTrue($this->exists('material_line', $e['duplicateLine']['id']));
        }
        self::assertNull($this->removalEvent('MISSION_INTERVENTION_REMOVED', $id));
    }

    public function test_an_invoice_or_statement_reference_refuses_the_deletion(): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $calcId = $this->settle($id);
        $c = $this->em->getConnection();
        $feeLine = array_values(array_filter($this->calcLines($calcId), fn ($l) => (int) $l['source_mission_intervention_id'] === $e['duplicate']))[0];
        $c->executeStatement("INSERT INTO firm_invoice (firm_id, status, period_start, period_end, total_amount, currency, legacy_source, document_type)
            VALUES (?, 'DRAFT', NOW(), NOW(), 0, 'EUR', 0, 'STANDARD')", [$this->firmId]);
        $invoiceId = (int) $c->lastInsertId();
        $c->executeStatement("INSERT INTO firm_invoice_line (invoice_id, mission_id, line_type, description_snapshot, firm_name_snapshot, unit_price, quantity, total_amount, financial_calculation_line_id, currency)
            VALUES (?, ?, 'INTERVENTION', 'PTG', 'Smith', 191, 1, 191, ?, 'EUR')", [$invoiceId, $id, $feeLine['id']]);

        $tm = $this->token($this->manager);
        $this->assertRefused($this->send($tm, 'DELETE', "/api/missions/$id/interventions/{$e['duplicate']}", ifMatch: 1), 'ENCODING_DELETION_FINANCIAL_DOCUMENT', $id, $e);
    }

    public function test_linked_catalogue_request_refuses_the_deletion(): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $request = (new MaterialItemRequest())->setMission($this->em->find(Mission::class, $id))
            ->setMissionIntervention($this->em->find(MissionIntervention::class, $e['duplicate']))
            ->setLabel('Vis fictive')->setCreatedBy($this->em->find(User::class, $this->instrumentist->getId()));
        $this->em->persist($request);
        $this->em->flush();

        $r = $this->send($this->token($this->manager), 'DELETE', "/api/missions/$id/interventions/{$e['duplicate']}", ifMatch: 1);
        $this->assertRefused($r, 'ENCODING_DELETION_LINKED_REQUESTS', $id, $e);
        self::assertSame(1, json_decode((string) $r->getContent(), true)['error']['linked']['materialItemRequests']);
    }

    public function test_stale_if_match_still_refuses_and_deletes_nothing(): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $r = $this->send($this->token($this->manager), 'DELETE', "/api/missions/$id/interventions/{$e['duplicate']}", ifMatch: 7);
        $this->assertRefused($r, 'ENCODING_CONCURRENT_MODIFICATION', $id, $e);
    }

    // ── Concurrence et atomicité ──────────────────────────────────────────────

    /**
     * Concurrence finance : un calcul provisoire est lu par un approbateur, une suppression D-192
     * l'invalide et valide sa transaction (autre connexion, autre EntityManager), puis l'approbateur
     * approuve et verrouille à partir de sa lecture périmée. Le calcul ne doit jamais devenir
     * approuvé ni verrouillé (donc jamais facturable). Ordre inverse : l'approbation validée
     * d'abord → la suppression est refusée (calcul actif).
     */
    public function test_approval_and_locking_never_revive_a_calculation_invalidated_by_a_concurrent_deletion(): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $tm = $this->token($this->manager);
        $calcId = $this->settle($id, approve: false, reopen: false);
        $this->ok($this->send($tm, 'POST', "/api/missions/$id/encoding/reopen", ['comment' => 'Correction (test D-192)']), 200, 'réouverture');
        $c = $this->em->getConnection();
        $c->executeStatement('UPDATE financial_calculation SET encoding_reopened_at = NULL WHERE id = ?', [$calcId]); // provisoire, non invalidé (état hérité)

        $finance = static::getContainer()->get(\App\Service\FinancialCalculationService::class);
        $approver = $this->em->find(User::class, $this->manager->getId());

        // 1. L'approbateur lit le calcul : CALCULATED, non obsolète.
        $this->em->clear();
        $stale = $this->em->find(FinancialCalculation::class, $calcId);
        $approver = $this->em->find(User::class, $this->manager->getId());
        self::assertFalse($stale->isObsolete());

        // 2. La suppression s'exécute et valide sa transaction, ailleurs.
        $other = new \Doctrine\ORM\EntityManager(DriverManager::getConnection($c->getParams(), $c->getConfiguration()), $this->em->getConfiguration(), $this->em->getEventManager());
        $mission2 = $other->find(Mission::class, $id);
        (new \App\Service\MissionEncodingLock($other))->run($mission2, fn () => (new \App\Service\EncodingDeletionService($other))->deleteIntervention($other->find(MissionIntervention::class, $e['duplicate'])));
        $other->getConnection()->close();
        self::assertFalse($this->exists('mission_intervention', $e['duplicate']));
        self::assertNotNull($c->fetchOne('SELECT encoding_reopened_at FROM financial_calculation WHERE id = ?', [$calcId]), 'calcul invalidé par la suppression');

        // 3. L'approbateur poursuit avec sa lecture périmée : approbation puis verrouillage refusés.
        foreach (['approve', 'lock'] as $action) {
            try {
                $finance->{$action}($stale, $approver);
                $refused = false;
            } catch (\App\Exception\FinancialCalculationIneligibleException) {
                $refused = true;
            }
            $row = $c->fetchAssociative('SELECT status, encoding_reopened_at FROM financial_calculation WHERE id = ?', [$calcId]);
            self::assertTrue($refused, "$action accepté sur un calcul invalidé entre-temps");
            self::assertSame('CALCULATED', $row['status'], "$action : statut inchangé en base");
            self::assertNotNull($row['encoding_reopened_at']);
        }
        // Ni facturable : aucune ligne de facture ne peut le reprendre (calcul ni approuvé ni verrouillé).
        self::assertSame(0, (int) $c->fetchOne('SELECT COUNT(*) FROM firm_invoice_line fil JOIN financial_calculation_line l ON l.id = fil.financial_calculation_line_id WHERE l.financial_calculation_id = ?', [$calcId]));
        // Le refus a fermé l'EntityManager (wrapInTransaction) : la requête s'arrête là en production.
        static::getContainer()->get('doctrine')->resetManager();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $c = $this->em->getConnection();
        $finance = static::getContainer()->get(\App\Service\FinancialCalculationService::class);

        // Ordre inverse : approbation validée d'abord, puis suppression → refus explicite, rien supprimé.
        $id2 = $this->mission();
        $e2 = $this->encode1151($id2);
        $calc2 = $this->settle($id2, approve: false, reopen: false);
        $this->ok($this->send($tm, 'POST', "/api/missions/$id2/encoding/reopen", ['comment' => 'Correction (test D-192)']), 200, 'réouverture');
        $c->executeStatement('UPDATE financial_calculation SET encoding_reopened_at = NULL WHERE id = ?', [$calc2]);
        $this->em->clear();
        $finance->approve($this->em->find(FinancialCalculation::class, $calc2), $this->em->find(User::class, $this->manager->getId()));
        $other = new \Doctrine\ORM\EntityManager(DriverManager::getConnection($c->getParams(), $c->getConfiguration()), $this->em->getConfiguration(), $this->em->getEventManager());
        try {
            (new \App\Service\MissionEncodingLock($other))->run($other->find(Mission::class, $id2), fn () => (new \App\Service\EncodingDeletionService($other))->deleteIntervention($other->find(MissionIntervention::class, $e2['duplicate'])));
            self::fail('suppression acceptée alors que le calcul vient d\'être approuvé');
        } catch (\App\Exception\EncodingDeletionException $ex) {
            self::assertSame('ENCODING_DELETION_FINANCIAL_ACTIVE', $ex->getErrorCode());
        } finally {
            $other->getConnection()->close();
        }
        self::assertTrue($this->exists('mission_intervention', $e2['duplicate']));
    }


    public function test_a_modification_committed_after_the_if_match_check_still_refuses_the_deletion(): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $service = static::getContainer()->get(\App\Service\EncodingDeletionService::class);
        $c = $this->em->getConnection();

        foreach (['mission_intervention' => $e['duplicate'], 'material_line' => $e['duplicateLine']['id']] as $table => $rowId) {
            // Version lue (et comparée à If-Match) en début de requête…
            $this->em->clear();
            $intervention = $this->em->find(MissionIntervention::class, $e['duplicate']);
            $this->em->getRepository(MaterialLine::class)->findBy(['missionIntervention' => $intervention]);
            // … puis une écriture concurrente est validée avant le verrou (Doctrine ne revérifie pas la version d'un DELETE).
            $c->executeStatement("UPDATE $table SET version = version + 1 WHERE id = ?", [$rowId]);

            $c->beginTransaction();
            try {
                $service->deleteIntervention($intervention);
                self::fail("suppression acceptée malgré la modification concurrente ($table)");
            } catch (\App\Exception\EncodingConcurrencyException $ex) {
                self::assertSame(409, $ex->getStatusCode());
            } finally {
                $c->rollBack();
            }
            self::assertTrue($this->exists('mission_intervention', $e['duplicate']));
            self::assertTrue($this->exists('material_line', $e['duplicateLine']['id']));
        }
    }


    public function test_deletion_waits_for_a_concurrent_financial_write_and_gives_up_cleanly(): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        $calcId = $this->settle($id);
        $tm = $this->token($this->manager);

        // Une autre transaction (approbation, verrouillage, facturation…) tient le calcul.
        $other = DriverManager::getConnection($this->em->getConnection()->getParams());
        $other->beginTransaction();
        $other->fetchOne('SELECT id FROM financial_calculation WHERE id = ? FOR UPDATE', [$calcId]);
        $this->em->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $r = $this->send($tm, 'DELETE', "/api/missions/$id/interventions/{$e['duplicate']}", ifMatch: 1);
        } finally {
            $other->rollBack();
            $other->close();
            $this->em->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 50');
        }
        $this->assertRefused($r, 'ENCODING_DELETION_BUSY', $id, $e);
    }

    public function test_a_failure_after_the_material_is_deleted_rolls_everything_back(): void
    {
        $id = $this->mission();
        $e = $this->encode1151($id);
        // Dépendance inconnue des contrôles : la base refuse la suppression de l'intervention APRÈS
        // celle de son matériel, dans la même transaction.
        $this->tempTable = 'd192_unknown_dependency_' . bin2hex(random_bytes(3));
        $c = $this->em->getConnection();
        $c->executeStatement("CREATE TABLE {$this->tempTable} (id INT AUTO_INCREMENT PRIMARY KEY, mission_intervention_id INT NOT NULL,
            CONSTRAINT fk_{$this->tempTable} FOREIGN KEY (mission_intervention_id) REFERENCES mission_intervention (id)) ENGINE=InnoDB");
        $c->executeStatement("INSERT INTO {$this->tempTable} (mission_intervention_id) VALUES (?)", [$e['duplicate']]);

        $r = $this->send($this->token($this->manager), 'DELETE', "/api/missions/$id/interventions/{$e['duplicate']}", ifMatch: 1);
        $this->assertRefused($r, 'ENCODING_DELETION_REFERENCED', $id, $e);
        self::assertNull($this->removalEvent('MISSION_MATERIAL_LINE_REMOVED', $id), 'la suppression du matériel est annulée elle aussi');
    }
}
