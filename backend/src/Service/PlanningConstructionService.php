<?php

namespace App\Service;

use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningVersion;
use App\Entity\ShiftPeriodConfig;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\PlanningVersionStatus;
use App\Enum\ReleasedRoomSlotStatus;
use App\Exception\PlanningAdjustmentsInvalidException;
use App\Service\Prestation\MultiRoomConfirmationService;
use App\Service\Prestation\MultiRoomExemption;
use App\Service\Prestation\PrestationGrouping;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * D-198 — the construction editor's rules: applies the manager's adjustments (modify, add,
 * remove, put back) on top of freshly computed lines — a generation preview or a reopened draft —
 * and says, line by line, what is impossible (BLOCKING) or worth knowing (WARNING / INFO).
 *
 * Writes nothing and never touches a recurring post: PlanningGeneratorServiceV2::generate() and
 * PlanningDraftService persist the composed lines, re-checking every assignment under lock.
 * The adjustments are always replayed on the current data, so a recalculation never loses one; an
 * adjustment made on values that changed meanwhile is kept and flagged (BASE_CHANGED).
 */
final class PlanningConstructionService
{
    public const FIELDS = ['surgeonId', 'siteId', 'instrumentistId', 'startTime', 'endTime'];
    public const ADDITION_PREFIX = 'add:';

    public const BLOCKING = 'BLOCKING';
    public const WARNING  = 'WARNING';
    public const INFO     = 'INFO';

    private const ACTIONS = ['MODIFY', 'ADD', 'REMOVE', 'INCLUDE'];
    private const MAX_ADJUSTMENTS = 2000;

    private readonly MultiRoomExemption $multiRoom;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PlanningConflictDetectionService $conflictDetection,
        private readonly MissionEligibilityService $eligibility,
        private readonly MultiRoomConfirmationService $multiRoomConfirmations,
        ?MultiRoomExemption $multiRoom = null,
    ) {
        $this->multiRoom = $multiRoom ?? new MultiRoomExemption($em);
    }

    /**
     * @param array<int, array<string, mixed>> $lines       preview() or draft lines
     * @param array<int, mixed>                $adjustments the client's adjustments (see normalize())
     * @param int[]                            $siteIds     sites of the planning being constructed
     * @param PlanningVersion|null             $version     the draft, null before the first generation
     * @param list<string>                     $confirmedKeys multi-room groups confirmed in the editor, not saved yet (D-156)
     * @return array{lines: list<array<string, mixed>>, unresolvedAdjustments: list<array<string, mixed>>}
     */
    public function compose(array $lines, array $adjustments, string $month, array $siteIds, ?PlanningVersion $version = null, array $confirmedKeys = []): array
    {
        $adjustments = self::normalize($adjustments);
        $siteIds     = array_map('intval', $siteIds);

        foreach ($lines as $i => $line) {
            $lines[$i] += [
                'lineKey' => null, 'manual' => false, 'modified' => false, 'removed' => false,
                'initial' => null, 'adjusted' => false, 'instrumentistAdjusted' => false, 'issues' => [],
            ];
        }
        if ($version === null) {
            $this->carryOverRemovals($lines, $month);
        }

        $unresolved = $this->applyAdjustments($lines, $adjustments, $month);
        $lines      = array_values($lines);

        $people = $this->loadPeople($lines);
        $sites  = $this->loadSites($lines, $siteIds);
        foreach ($lines as $i => $line) {
            if ($line['adjusted']) {
                $lines[$i] = self::refreshNames($line, $people, $sites);
            }
        }
        $this->validate($lines, $people, $sites, $month, $siteIds, $version, $adjustments !== []);

        if ($version !== null && $adjustments === [] && $confirmedKeys === []) {
            // The draft exactly as saved: its groups were read from its missions (reopen()).
            return ['lines' => $lines, 'unresolvedAdjustments' => $unresolved];
        }
        PrestationGrouping::annotatePreviewLines($lines);
        $this->multiRoomConfirmations->annotateComposedLines($lines, $version, $confirmedKeys);

        return ['lines' => $lines, 'unresolvedAdjustments' => $unresolved];
    }

    /**
     * Refuses a save when an adjustment of this very request is impossible. An issue on a line
     * the manager did not adjust now never blocks the save: it is shown, and deploy() refuses it.
     *
     * @param array{lines: list<array<string, mixed>>, unresolvedAdjustments: list<array<string, mixed>>} $composed
     */
    public static function assertSavable(array $composed): void
    {
        $invalid = array_values(array_filter(
            $composed['lines'],
            static fn (array $l) => $l['adjusted'] && $l['status'] !== 'SKIPPED' && self::hasBlockingIssue($l),
        ));
        if ($invalid !== [] || $composed['unresolvedAdjustments'] !== []) {
            throw new PlanningAdjustmentsInvalidException($invalid, $composed['unresolvedAdjustments']);
        }
    }

    // ── Adjustments ──────────────────────────────────────────────────────────

    /**
     * Shape check only (400). One adjustment per line:
     *  - MODIFY  {lineKey, base: {field: value seen}, changes: {field: value}}
     *  - ADD     {lineKey: "add:<client id>", values: {date, siteId, surgeonId, missionType, startTime, endTime, instrumentistId?}}
     *  - REMOVE  {lineKey}
     *  - INCLUDE {lineKey, base?, changes?} — puts a removed occurrence back
     *
     * @param array<int, mixed> $adjustments
     * @return array<string, array{action: string, base: array<string, mixed>, changes: array<string, mixed>}>
     */
    private static function normalize(array $adjustments): array
    {
        if (count($adjustments) > self::MAX_ADJUSTMENTS) {
            throw new BadRequestHttpException('Trop d\'ajustements.');
        }
        $byKey = [];
        foreach ($adjustments as $a) {
            $key    = is_array($a) ? ($a['lineKey'] ?? null) : null;
            $action = is_array($a) ? ($a['action'] ?? null) : null;
            if (!is_string($key) || preg_match('/^[A-Za-z0-9:_-]{1,80}$/', $key) !== 1 || !in_array($action, self::ACTIONS, true)) {
                throw new BadRequestHttpException('Ajustement invalide : lineKey et action sont requis.');
            }
            if (isset($byKey[$key])) {
                throw new BadRequestHttpException('Un seul ajustement par ligne.');
            }
            $isAddition = $action === 'ADD';
            if ($isAddition !== str_starts_with($key, self::ADDITION_PREFIX) && $isAddition) {
                throw new BadRequestHttpException('Un ajout porte une clé « add: ».');
            }
            $changes = $a[$isAddition ? 'values' : 'changes'] ?? [];
            $base    = $a['base'] ?? [];
            if (!is_array($changes) || !is_array($base)) {
                throw new BadRequestHttpException('Ajustement invalide.');
            }
            $byKey[$key] = [
                'action'  => $action,
                'base'    => self::normalizeValues($base),
                'changes' => self::normalizeValues($changes) + ($isAddition ? self::additionIdentity($changes) : []),
            ];
        }

        return $byKey;
    }

    /** @return array<string, int|string|null> */
    private static function normalizeValues(array $values): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            if (!array_key_exists($field, $values)) {
                continue;
            }
            $value = $values[$field];
            if ($field === 'startTime' || $field === 'endTime') {
                if (!is_string($value) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
                    throw new BadRequestHttpException(sprintf('%s doit être une heure HH:MM.', $field));
                }
                $out[$field] = $value;
                continue;
            }
            if ($value === null && $field === 'instrumentistId') {
                $out[$field] = null;
                continue;
            }
            if (!is_int($value) || $value <= 0) {
                throw new BadRequestHttpException(sprintf('%s invalide.', $field));
            }
            $out[$field] = $value;
        }

        return $out;
    }

    /** @return array{date: string, missionType: string} */
    private static function additionIdentity(array $values): array
    {
        foreach (['surgeonId', 'siteId', 'startTime', 'endTime'] as $required) {
            if (($values[$required] ?? null) === null) {
                throw new BadRequestHttpException(sprintf('%s est requis pour un ajout.', $required));
            }
        }
        $date = is_string($values['date'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $values['date']) : false;
        if ($date === false || $date->format('Y-m-d') !== $values['date']) {
            throw new BadRequestHttpException('date est requise pour un ajout (AAAA-MM-JJ).');
        }
        $type = MissionType::tryFrom((string) ($values['missionType'] ?? ''));
        if (!in_array($type, [MissionType::BLOCK, MissionType::CONSULTATION], true)) {
            throw new BadRequestHttpException('missionType doit être BLOCK ou CONSULTATION.');
        }

        return ['date' => $values['date'], 'missionType' => $type->value];
    }

    /**
     * Regenerating a published month proposes again the occurrences its planning left out: they
     * come back marked as removed (the manager may put them back), never silently.
     *
     * @param array<int, array<string, mixed>> &$lines
     */
    private function carryOverRemovals(array &$lines, string $month): void
    {
        $rows = $this->em->createQuery(
            'SELECT v.removedOccurrences AS removed FROM App\Entity\PlanningVersion v
             WHERE v.periodStart = :monthStart AND v.status = :active AND v.removedOccurrences IS NOT NULL',
        )
            ->setParameter('monthStart', new \DateTimeImmutable($month . '-01'), Types::DATE_IMMUTABLE)
            ->setParameter('active', PlanningVersionStatus::ACTIVE)
            ->getArrayResult();
        self::markRemoved($lines, array_merge([], ...array_map(static fn (array $r) => $r['removed'] ?? [], $rows ?: [])));
    }

    /**
     * An occurrence removed by hand stays visible, out of the planning (SKIPPED), unless a mission
     * holds it again.
     *
     * @param array<int, array<string, mixed>> &$lines
     * @param list<string> $keys
     */
    public static function markRemoved(array &$lines, array $keys): void
    {
        $removed = array_flip($keys);
        foreach ($lines as $i => $line) {
            if (($line['existingMissionId'] ?? null) === null && isset($removed[$line['lineKey'] ?? ''])) {
                $lines[$i]['removed'] = true;
                $lines[$i]['status']  = 'SKIPPED';
            }
        }
    }

    /**
     * Lines sent by a client that only knows the status SKIPPED (before D-198): an occurrence it
     * ignored is a removal, unless the planning itself ($current, just composed) leaves it out
     * (surgeon absent) or it is already published. An occurrence already removed stays so, sent
     * back or not.
     *
     * @param array<int, array<string, mixed>> $lines
     * @param array<int, array<string, mixed>> $current
     * @return array<int, array<string, mixed>>
     */
    public static function withRemovals(array $lines, array $current): array
    {
        $byKey = [];
        foreach ($current as $line) {
            if ((int) $line['postId'] > 0) {
                $byKey[PlanningGeneratorServiceV2::occurrenceKeyOf($line)] = $line;
            }
        }
        foreach ($lines as $i => $line) {
            $key = (int) ($line['postId'] ?? 0) > 0 ? PlanningGeneratorServiceV2::occurrenceKeyOf($line) : null;
            $now = $byKey[$key] ?? null;
            if ($now === null) {
                continue;
            }
            unset($byKey[$key]);
            if ($now['removed'] || (($line['status'] ?? null) === 'SKIPPED' && $now['status'] !== 'SKIPPED' && !self::isLocked($now))) {
                $lines[$i] = array_merge($line, ['status' => 'SKIPPED', 'removed' => true]);
            }
        }

        return [...$lines, ...array_values(array_filter($byKey, static fn (array $l) => $l['removed']))];
    }

    /**
     * @param array<int, array<string, mixed>> &$lines
     * @param array<string, array{action: string, base: array<string, mixed>, changes: array<string, mixed>}> $adjustments
     * @return list<array<string, mixed>> adjustments kept but without a line to apply to
     */
    private function applyAdjustments(array &$lines, array $adjustments, string $month): array
    {
        $index = [];
        foreach ($lines as $i => $line) {
            if ($line['lineKey'] !== null) {
                $index[$line['lineKey']] = $i;
            }
        }

        $unresolved = [];
        foreach ($adjustments as $key => $a) {
            $i = $index[$key] ?? null;

            if ($a['action'] === 'ADD') {
                // Already saved by an earlier attempt of the same addition: never added twice.
                if ($i === null) {
                    $lines[] = self::newLine($key, $a['changes']);
                }
                continue;
            }
            if ($i === null) {
                if ($a['action'] !== 'REMOVE') {
                    $unresolved[] = self::unresolved($key, $a, 'LINE_NOT_FOUND', 'Ce poste n\'existe plus dans le planning recalculé : votre modification ne peut plus s\'appliquer.');
                }
                continue;
            }
            $line = $lines[$i];
            if (self::isLocked($line)) {
                $unresolved[] = self::unresolved($key, $a, 'LINE_LOCKED', 'Cette mission est déjà publiée : elle ne se modifie plus depuis la construction du planning.', $line);
                continue;
            }

            if ($a['action'] === 'REMOVE') {
                $lines[$i] = array_merge($line, ['removed' => true, 'adjusted' => true, 'status' => 'SKIPPED']);
                continue;
            }
            if ($line['status'] === 'SKIPPED' && !($line['removed'] && $a['action'] === 'INCLUDE')) {
                $unresolved[] = self::unresolved($key, $a, 'LINE_NOT_IN_PLANNING', $line['removed']
                    ? 'Ce poste a été retiré du planning entre-temps : remettez-le dans le planning pour le modifier.'
                    : sprintf('%s est désormais absent : ce poste n\'a plus lieu. Ajoutez un poste ponctuel si un autre chirurgien opère ce jour-là.', $line['surgeonName']), $line);
                continue;
            }
            if ($line['removed']) {
                $line['removed']  = false;
                $line['adjusted'] = true;
                $line['status']   = $line['instrumentistId'] !== null ? 'COVERED' : 'UNCOVERED';
            }

            $before = array_intersect_key($line, array_flip(self::FIELDS));
            foreach ($a['changes'] as $field => $value) {
                if (array_key_exists($field, $a['base']) && $a['base'][$field] !== $before[$field] && $value !== $before[$field]) {
                    $line['issues'][] = self::issue('BASE_CHANGED', self::BLOCKING, $field, 'La valeur d\'origine a changé depuis votre modification : confirmez votre choix ou reprenez la valeur actuelle.') + ['current' => $before[$field]];
                }
                $line[$field] = $value;
            }
            $after = array_intersect_key($line, array_flip(self::FIELDS));
            if ($after !== $before) {
                $line['adjusted']      = true;
                $line['freedFrom']     = false;
                $line['instrumentistAdjusted'] = $after['instrumentistId'] !== $before['instrumentistId'];
                $line['blockedReason'] = null;
                if (!$line['manual']) {
                    $line['initial'] ??= $before;
                    $line['modified'] = $after !== array_replace($before, array_intersect_key($line['initial'], $before));
                }
            }
            $lines[$i] = $line;
        }

        return $unresolved;
    }

    /** @param array<string, mixed> $values */
    private static function newLine(string $key, array $values): array
    {
        return [
            'date'                      => $values['date'],
            'postId'                    => 0,
            'lineKey'                   => $key,
            'occurrenceDate'            => null,
            'surgeonId'                 => $values['surgeonId'],
            'surgeonName'               => '',
            'missionType'               => $values['missionType'],
            'startTime'                 => $values['startTime'],
            'endTime'                   => $values['endTime'],
            'siteId'                    => $values['siteId'],
            'siteName'                  => null,
            'instrumentistId'           => $values['instrumentistId'] ?? null,
            'instrumentistName'         => '',
            'status'                    => 'UNCOVERED',
            'existingMissionId'         => null,
            'existingInstrumentistId'   => null,
            'existingInstrumentistName' => null,
            'existingMissionStatus'     => null,
            'freedFrom'                 => false,
            'blockedReason'             => null,
            'surgeonPhotoPath'          => null,
            'instrumentistPhotoPath'    => null,
            'manual'                    => true,
            'modified'                  => false,
            'removed'                   => false,
            'initial'                   => null,
            'adjusted'                  => true,
            'instrumentistAdjusted'     => ($values['instrumentistId'] ?? null) !== null,
            'issues'                    => [],
        ];
    }

    /** @return array<string, mixed> */
    private static function unresolved(string $key, array $adjustment, string $code, string $message, ?array $line = null): array
    {
        return [
            'lineKey'     => $key,
            'action'      => $adjustment['action'],
            'code'        => $code,
            'message'     => $message,
            'date'        => $line['date'] ?? null,
            'surgeonName' => $line['surgeonName'] ?? null,
        ];
    }

    /** A mission already published (or cancelled): shown as it is, never changed from here (R-01). */
    private static function isLocked(array $line): bool
    {
        $status = $line['existingMissionStatus'] ?? null;

        return $status !== null && $status !== MissionStatus::DRAFT->value;
    }

    // ── Validation ───────────────────────────────────────────────────────────

    /**
     * One preload per kind of fact for the whole month, then everything in memory.
     *
     * @param list<array<string, mixed>> &$lines
     * @param array<int, User>     $people
     * @param array<int, Hospital> $sites
     * @param int[]                $siteIds
     */
    private function validate(array &$lines, array $people, array $sites, string $month, array $siteIds, ?PlanningVersion $version, bool $hasAdjustments): void
    {
        $from = new \DateTimeImmutable($month . '-01');
        $to   = $from->modify('last day of this month');

        $active = array_filter($lines, static fn (array $l) => $l['status'] !== 'SKIPPED' && !self::isLocked($l));
        if ($active === []) {
            return;
        }

        $affiliations = $this->loadAffiliations(array_keys($people), array_keys($sites));
        $absences     = $this->loadAbsences(array_keys($people), $from, $to);
        $incompatible = $this->eligibility->activeIncompatiblePairs(array_column($active, 'surgeonId'));
        $envelopes    = $this->loadSiteHours(array_keys($sites));
        $freeRooms    = $this->loadFreeRooms($active, $from, $to);

        $releasedRooms = $this->loadReleasedOccurrences($active);

        // Every other mission of these people, on any site. Those the lines stand for are compared
        // through the lines (their edited values), never through their saved row.
        $represented = [];
        foreach ($lines as $line) {
            if (($line['existingMissionId'] ?? null) !== null && !self::isLocked($line)) {
                $represented[(int) $line['existingMissionId']] = true;
            }
        }
        $pool = array_map(
            static fn (array $missions) => array_values(array_filter($missions, static fn (Mission $m) => !isset($represented[(int) $m->getId()]))),
            $this->conflictDetection->preloadActiveMissionsForPeriod($from->format('Y-m-d'), $to->format('Y-m-d')),
        );
        $now = Clock::get()->now();

        foreach ($active as $i => $line) {
            $issues        = $line['issues'];
            $surgeon       = $people[$line['surgeonId']] ?? null;
            $site          = $sites[$line['siteId']] ?? null;
            $instrumentist = $line['instrumentistId'] !== null ? ($people[$line['instrumentistId']] ?? null) : null;
            $type          = MissionType::tryFrom((string) $line['missionType']);
            $touched       = self::isTouched($line);
            $timesValid    = $line['startTime'] < $line['endTime'];
            [$startAt, $endAt] = self::slot($line);
            $isOver = $endAt <= $now;

            if ($line['date'] < $from->format('Y-m-d') || $line['date'] > $to->format('Y-m-d')) {
                $issues[] = self::issue('DATE_OUT_OF_PERIOD', self::BLOCKING, 'date', 'Cette date est hors du mois en construction.');
            }
            if (!$timesValid) {
                $issues[] = self::issue('INVALID_HOURS', self::BLOCKING, 'endTime', 'L\'heure de fin doit suivre l\'heure de début.');
            }
            if ($site === null || !in_array((int) $line['siteId'], $siteIds, true)) {
                $issues[] = self::issue('SITE_OUT_OF_SCOPE', self::BLOCKING, 'siteId', 'Ce site ne fait pas partie du planning en construction.');
            } elseif ($touched && $timesValid && !self::withinHours($line, $envelopes[$line['siteId']] ?? null)) {
                $issues[] = self::issue('HOURS_OUTSIDE_SITE_PERIODS', self::WARNING, 'startTime', sprintf('Ces horaires sortent des périodes configurées pour %s.', $site->getName()));
            }

            // Surgeon
            if ($surgeon === null || !$surgeon->isActive() || !in_array('ROLE_SURGEON', $surgeon->getRoles(), true)) {
                if ($touched) {
                    $issues[] = self::issue('SURGEON_INVALID', self::BLOCKING, 'surgeonId', 'Ce chirurgien n\'est pas un chirurgien actif.');
                }
            }
            if ($surgeon !== null) {
                $name = $surgeon->getDrName();
                if (self::isAbsent($absences, $line['surgeonId'], $line['date'])) {
                    $issues[] = self::issue('SURGEON_ABSENT', self::BLOCKING, 'surgeonId', sprintf('%s est en absence ce jour-là : sans autre chirurgien, ce poste ne sera pas publié.', $name));
                }
                // Exceptional assignment allowed (ADR D-198): said, never blocked, nothing affiliated.
                if ($site !== null && !isset($affiliations[$line['surgeonId'] . '|' . $line['siteId']])) {
                    $issues[] = self::issue('SURGEON_NOT_AFFILIATED', self::WARNING, 'surgeonId', sprintf('%s n\'est pas affilié à %s. L\'affectation reste possible à titre exceptionnel.', $name, $site->getName()));
                }
                if ($site !== null && $timesValid) {
                    foreach ($this->conflictDetection->findConflictsInPool($line['surgeonId'], $startAt, $endAt, $pool, null, $site) as $other) {
                        $issues[] = self::conflictIssue('SURGEON_CONFLICT', 'surgeonId', $name, $other->getSite()?->getName(), $other->getStartAt()->format('H:i'), $other->getEndAt()->format('H:i')) + ['relatedMissionId' => $other->getId()];
                    }
                    if ($touched) {
                        foreach ($pool[$line['surgeonId']] ?? [] as $other) {
                            if ($other->getSurgeon()?->getId() === $line['surgeonId'] && $other->getSite()?->getId() === $line['siteId']
                                && $other->getType() === $type && $other->getStartAt() < $endAt && $startAt < $other->getEndAt()) {
                                $duplicate = self::duplicateIssue($type, $other->getStartAt() == $startAt && $other->getEndAt() == $endAt);
                                if ($duplicate !== null) {
                                    $issues[] = $duplicate + ['relatedMissionId' => $other->getId()];
                                }
                            }
                        }
                    }
                }
            }

            // Instrumentist — the rules of MissionEligibilityService::evaluateForReassignment().
            if ($line['instrumentistId'] !== null) {
                $name = $instrumentist !== null ? self::displayName($instrumentist) : '';
                if ($instrumentist === null || !$instrumentist->isActive() || !in_array('ROLE_INSTRUMENTIST', $instrumentist->getRoles(), true)) {
                    $issues[] = self::issue('INSTRUMENTIST_INVALID', self::BLOCKING, 'instrumentistId', 'Cette personne n\'est pas instrumentiste active.');
                } else {
                    if ($site !== null && !$isOver && !isset($affiliations[$line['instrumentistId'] . '|' . $line['siteId']])) {
                        $issues[] = self::issue('INSTRUMENTIST_NOT_AFFILIATED', self::BLOCKING, 'instrumentistId', sprintf('%s n\'est pas affilié(e) à %s.', $name, $site->getName()));
                    }
                    if (self::isAbsent($absences, $line['instrumentistId'], $line['date'])) {
                        $issues[] = self::issue('INSTRUMENTIST_ABSENT', self::BLOCKING, 'instrumentistId', sprintf('%s est en absence ce jour-là.', $name));
                    }
                    if (isset($incompatible[$line['surgeonId'] . '-' . $line['instrumentistId']])) {
                        $issues[] = self::issue('SURGEON_INCOMPATIBILITY', self::BLOCKING, 'instrumentistId', sprintf('%s et %s sont incompatibles.', $name, $surgeon?->getDrName() ?? 'ce chirurgien'));
                    }
                    if ($timesValid) {
                        foreach ($this->conflictDetection->findConflictsInPool($line['instrumentistId'], $startAt, $endAt, $pool) as $other) {
                            if (PrestationGrouping::isMultiRoomSlot($other, $instrumentist, $surgeon, $site, $type, $startAt, $endAt)
                                && $this->multiRoom->allows($other, null, $instrumentist, $endAt, MissionStatus::DRAFT, $version?->getId())) {
                                continue;
                            }
                            $issues[] = self::conflictIssue('INSTRUMENTIST_CONFLICT', 'instrumentistId', $name, $other->getSite()?->getName(), $other->getStartAt()->format('H:i'), $other->getEndAt()->format('H:i')) + ['relatedMissionId' => $other->getId()];
                        }
                    }
                }
            }

            // The usual surgeon's absence already released this room (offered, or taken over): it is
            // given from « Salles disponibles », never a second time from here.
            if ($line['adjusted'] && isset($releasedRooms[$line['lineKey']]) && $releasedRooms[$line['lineKey']] !== $line['surgeonId']) {
                $issues[] = self::issue('ROOM_ALREADY_RELEASED', self::BLOCKING, 'surgeonId', 'Cette salle a été libérée par une absence et est déjà proposée dans « Salles disponibles » : elle ne peut pas être attribuée ici en plus.');
            }

            if ($line['manual'] && isset($freeRooms[$line['siteId'] . '|' . $line['date']])) {
                $issues[] = self::issue('FREE_ROOM_SAME_DAY', self::INFO, 'siteId', 'Une salle libre est proposée aux chirurgiens sur ce site ce jour-là : cet ajout ne la réserve pas.');
            }

            $lines[$i]['issues'] = $issues;
        }

        $this->validateBetweenLines($lines, array_keys($active), $people, $version !== null);

        foreach (array_keys($active) as $i) {
            // Without any adjustment, a CONFLICT found by the generator or by the deploy check stays.
            if ($hasAdjustments || $lines[$i]['status'] !== 'CONFLICT') {
                $lines[$i]['status'] = self::statusOf($lines[$i]);
            }
        }
    }

    /**
     * Two lines of the planning giving one person overlapping slots, or proposing twice the same
     * thing. The issue is put on the line the manager adjusted; between two untouched lines, on
     * the later one before the first generation (the generator keeps the first), on both in a draft.
     *
     * @param list<array<string, mixed>> &$lines
     * @param int[]            $indexes
     * @param array<int, User> $people
     */
    private function validateBetweenLines(array &$lines, array $indexes, array $people, bool $isDraft): void
    {
        $byDate = [];
        foreach ($indexes as $i) {
            if ($lines[$i]['startTime'] < $lines[$i]['endTime']) {
                $byDate[$lines[$i]['date']][] = $i;
            }
        }
        foreach ($byDate as $day) {
            foreach ($day as $n => $i) {
                foreach (array_slice($day, $n + 1) as $j) {
                    [$a, $b] = [$lines[$i], $lines[$j]];
                    if (!($a['startTime'] < $b['endTime'] && $b['startTime'] < $a['endTime'])) {
                        continue;
                    }
                    $sameSurgeon = $a['surgeonId'] === $b['surgeonId'];
                    $sameSite    = $a['siteId'] === $b['siteId'];
                    $bothBlock   = $a['missionType'] === MissionType::BLOCK->value && $b['missionType'] === MissionType::BLOCK->value;

                    if ($sameSurgeon && !$sameSite) {
                        $this->pairIssue($lines, $i, $j, $isDraft, 'SURGEON_CONFLICT', 'surgeonId', ($people[$a['surgeonId']] ?? null)?->getDrName() ?? '');
                    }
                    if ($a['instrumentistId'] !== null && $a['instrumentistId'] === $b['instrumentistId'] && !($sameSurgeon && $sameSite && $bothBlock)) {
                        $person = $people[$a['instrumentistId']] ?? null;
                        $this->pairIssue($lines, $i, $j, $isDraft, 'INSTRUMENTIST_CONFLICT', 'instrumentistId', $person !== null ? self::displayName($person) : '');
                    }
                    if ($sameSurgeon && $sameSite && $a['missionType'] === $b['missionType']) {
                        $duplicate = self::duplicateIssue(MissionType::tryFrom($a['missionType']), $a['startTime'] === $b['startTime'] && $a['endTime'] === $b['endTime']);
                        if ($duplicate !== null) {
                            foreach ([[$i, $b], [$j, $a]] as [$index, $other]) {
                                if (self::isTouched($lines[$index])) {
                                    $lines[$index]['issues'][] = $duplicate + ['relatedLineKey' => $other['lineKey']];
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /** @param list<array<string, mixed>> &$lines */
    private function pairIssue(array &$lines, int $i, int $j, bool $isDraft, string $code, string $field, string $name): void
    {
        [$first, $second] = [self::isTouched($lines[$i]), self::isTouched($lines[$j])];
        $targets = $first === $second
            ? ($first || $isDraft ? [[$i, $j], [$j, $i]] : [[$j, $i]])
            : ($first ? [[$i, $j]] : [[$j, $i]]);
        foreach ($targets as [$index, $other]) {
            $o = $lines[$other];
            $lines[$index]['issues'][] = self::conflictIssue($code, $field, $name, $o['siteName'], $o['startTime'], $o['endTime']) + ['relatedLineKey' => $o['lineKey']];
        }
    }

    /** The same consultation twice is refused; a second BLOC may be a second room (D-119). */
    private static function duplicateIssue(?MissionType $type, bool $sameTimes): ?array
    {
        if ($type === MissionType::BLOCK) {
            return self::issue('DOUBLE_ROOM', self::WARNING, 'startTime', 'Ce chirurgien a déjà un bloc sur ce site au même moment : à conserver seulement s\'il s\'agit d\'une seconde salle.');
        }

        return $sameTimes ? self::issue('DUPLICATE_CONSULTATION', self::BLOCKING, 'startTime', 'Cette consultation existe déjà dans le planning.') : null;
    }

    private static function statusOf(array $line): string
    {
        if (self::hasBlockingIssue($line)) {
            return 'CONFLICT';
        }
        if (!$line['adjusted'] && $line['status'] !== 'CONFLICT') {
            return $line['status'];
        }

        return $line['instrumentistId'] !== null ? 'COVERED' : 'UNCOVERED';
    }

    public static function hasBlockingIssue(array $line): bool
    {
        return in_array(self::BLOCKING, array_column($line['issues'] ?? [], 'severity'), true);
    }

    private static function isTouched(array $line): bool
    {
        return $line['adjusted'] || $line['manual'] || $line['modified'];
    }

    /** @return array{code: string, severity: string, field: string, message: string} */
    private static function issue(string $code, string $severity, string $field, string $message): array
    {
        return ['code' => $code, 'severity' => $severity, 'field' => $field, 'message' => $message];
    }

    private static function conflictIssue(string $code, string $field, string $name, ?string $siteName, string $start, string $end): array
    {
        return self::issue($code, self::BLOCKING, $field, sprintf('%s a déjà un créneau de %s à %s%s.', $name, $start, $end, $siteName !== null ? ' (' . $siteName . ')' : ''));
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} business time (D-066) */
    private static function slot(array $line): array
    {
        $tz = new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE);

        return [new \DateTimeImmutable($line['date'] . ' ' . $line['startTime'], $tz), new \DateTimeImmutable($line['date'] . ' ' . $line['endTime'], $tz)];
    }

    /** @param array{0: string, 1: string}|null $envelope */
    private static function withinHours(array $line, ?array $envelope): bool
    {
        return $envelope !== null && $line['startTime'] >= $envelope[0] && $line['endTime'] <= $envelope[1];
    }

    private static function isAbsent(array $absences, int $userId, string $date): bool
    {
        foreach ($absences[$userId] ?? [] as [$start, $end]) {
            if ($start <= $date && $date <= $end) {
                return true;
            }
        }

        return false;
    }

    // ── Loading ──────────────────────────────────────────────────────────────

    /** @return array<int, User> */
    private function loadPeople(array $lines): array
    {
        $ids = array_values(array_unique(array_filter([...array_column($lines, 'surgeonId'), ...array_column($lines, 'instrumentistId')])));

        return $this->byId(User::class, $ids);
    }

    /** @return array<int, Hospital> */
    private function loadSites(array $lines, array $siteIds): array
    {
        return $this->byId(Hospital::class, array_values(array_unique(array_filter([...array_column($lines, 'siteId'), ...$siteIds]))));
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param int[] $ids
     * @return array<int, T>
     */
    private function byId(string $class, array $ids): array
    {
        $map = [];
        foreach ($ids !== [] ? $this->em->getRepository($class)->findBy(['id' => $ids]) : [] as $entity) {
            $map[(int) $entity->getId()] = $entity;
        }

        return $map;
    }

    /** @return array<string, true> "userId|siteId" */
    private function loadAffiliations(array $userIds, array $siteIds): array
    {
        $rows = $this->em->createQuery(
            'SELECT IDENTITY(sm.user) AS userId, IDENTITY(sm.site) AS siteId FROM App\Entity\SiteMembership sm
             WHERE sm.user IN (:affiliatedUsers) AND sm.site IN (:affiliatedSites)',
        )
            ->setParameter('affiliatedUsers', $userIds)
            ->setParameter('affiliatedSites', $siteIds)
            ->getArrayResult();

        return array_fill_keys(array_map(static fn (array $r) => $r['userId'] . '|' . $r['siteId'], $rows), true);
    }

    /** @return array<int, list<array{0: string, 1: string}>> */
    private function loadAbsences(array $userIds, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->em->createQuery(
            'SELECT IDENTITY(a.user) AS userId, a.dateStart AS dateStart, a.dateEnd AS dateEnd FROM App\Entity\Absence a
             WHERE a.user IN (:absentUsers) AND a.dateStart <= :absentTo AND a.dateEnd >= :absentFrom',
        )
            ->setParameter('absentUsers', $userIds)
            ->setParameter('absentFrom', $from, Types::DATE_IMMUTABLE)
            ->setParameter('absentTo', $to, Types::DATE_IMMUTABLE)
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['userId']][] = [$row['dateStart']->format('Y-m-d'), $row['dateEnd']->format('Y-m-d')];
        }

        return $map;
    }

    /** @return array<int, array{0: string, 1: string}> earliest start and latest end of the site's active periods */
    private function loadSiteHours(array $siteIds): array
    {
        $hours = [];
        foreach ($this->em->getRepository(ShiftPeriodConfig::class)->findBy(['site' => $siteIds, 'active' => true]) as $config) {
            $id    = (int) $config->getSite()->getId();
            $start = $config->getStartTime()->format('H:i');
            $end   = $config->getEndTime()->format('H:i');
            $hours[$id] = [min($hours[$id][0] ?? $start, $start), max($hours[$id][1] ?? $end, $end)];
        }

        return $hours;
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @return array<string, int> lineKey => surgeon whose absence released the room of this occurrence
     */
    private function loadReleasedOccurrences(array $lines): array
    {
        $postIds = array_values(array_unique(array_column(array_filter($lines, static fn (array $l) => $l['adjusted'] && $l['postId'] > 0), 'postId')));
        if ($postIds === []) {
            return [];
        }
        $rows = $this->em->createQuery(
            'SELECT s.postId AS postId, s.occurrenceDate AS date, IDENTITY(s.surgeon) AS surgeonId FROM App\Entity\ReleasedOperatingRoomSlot s
             WHERE s.postId IN (:releasedPosts) AND s.surgeon IS NOT NULL AND s.status IN (:releasedStatuses)',
        )
            ->setParameter('releasedPosts', $postIds)
            ->setParameter('releasedStatuses', [ReleasedRoomSlotStatus::AVAILABLE, ReleasedRoomSlotStatus::CLAIMED])
            ->getArrayResult();
        $map = [];
        foreach ($rows as $row) {
            $map[$row['postId'] . '_' . $row['date']->format('Y-m-d')] = (int) $row['surgeonId'];
        }

        return $map;
    }

    /** @return array<string, true> "siteId|date" of the rooms offered to the surgeons, near a manual addition */
    private function loadFreeRooms(array $lines, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $siteIds = array_values(array_unique(array_column(array_filter($lines, static fn (array $l) => $l['manual']), 'siteId')));
        if ($siteIds === []) {
            return [];
        }
        $rows = $this->em->createQuery(
            'SELECT IDENTITY(s.site) AS siteId, s.occurrenceDate AS date FROM App\Entity\ReleasedOperatingRoomSlot s
             WHERE s.site IN (:roomSites) AND s.status = :roomStatus AND s.occurrenceDate BETWEEN :roomFrom AND :roomTo',
        )
            ->setParameter('roomSites', $siteIds)
            ->setParameter('roomStatus', ReleasedRoomSlotStatus::AVAILABLE)
            ->setParameter('roomFrom', $from, Types::DATE_IMMUTABLE)
            ->setParameter('roomTo', $to, Types::DATE_IMMUTABLE)
            ->getArrayResult();

        return array_fill_keys(array_map(static fn (array $r) => $r['siteId'] . '|' . $r['date']->format('Y-m-d'), $rows), true);
    }

    /**
     * @param array<int, User>     $people
     * @param array<int, Hospital> $sites
     */
    private static function refreshNames(array $line, array $people, array $sites): array
    {
        $surgeon       = $people[$line['surgeonId']] ?? null;
        $instrumentist = $line['instrumentistId'] !== null ? ($people[$line['instrumentistId']] ?? null) : null;

        return array_merge($line, [
            'surgeonName'            => $surgeon !== null ? self::displayName($surgeon) : '',
            'surgeonPhotoPath'       => $surgeon?->getProfilePicturePath(),
            'siteName'               => ($sites[$line['siteId']] ?? null)?->getName(),
            'instrumentistName'      => $instrumentist !== null ? self::displayName($instrumentist) : '',
            'instrumentistPhotoPath' => $instrumentist?->getProfilePicturePath(),
        ]);
    }

    private static function displayName(User $user): string
    {
        $name = trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? ''));

        return $name !== '' ? $name : ($user->getEmail() ?? '');
    }
}
