<?php

namespace App\Service\Availability;

use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Entity\Mission;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * D-196 (B01-4) — THE source of an instrumentist's blocking engagements.
 *
 * A mission blocks its instrumentist's interval [startAt, endAt) if and only if an
 * instrumentist is attached to it AND its status is not CANCELLED nor REJECTED — i.e. one of
 * BLOCKING_MISSION_STATUSES below (the explicit list derived from the real MissionStatus enum).
 * An OPEN mission without instrumentist blocks nobody. The check is global by construction:
 * filtered by person only, never by site, site group or PlanningVersion.
 *
 * Every eligibility / conflict read of an instrumentist's time overlaps goes through this
 * class (architecture test InstrumentistCommitmentArchitectureTest). Non-Mission engagements
 * (future accepted pre-assignments) plug in through InstrumentistCommitmentSource: with no
 * source registered, they cost no query at all.
 */
final class InstrumentistCommitmentReader
{
    /** B01-4 — every MissionStatus except CANCELLED and REJECTED. */
    public const BLOCKING_MISSION_STATUSES = [
        MissionStatus::DRAFT,
        MissionStatus::OPEN,
        MissionStatus::DECLARED,
        MissionStatus::ASSIGNED,
        MissionStatus::IN_PROGRESS,
        MissionStatus::ENCODING_IN_PROGRESS,
        MissionStatus::SUBMITTED,
        MissionStatus::VALIDATED,
        MissionStatus::CLOSED,
    ];

    /** The only statuses that never block (a mission called off, or that never happened). */
    public const NON_BLOCKING_MISSION_STATUSES = [
        MissionStatus::CANCELLED,
        MissionStatus::REJECTED,
    ];

    /**
     * D-196 (correctif de portée des verrous) — index de mission.instrumentist_id (clé
     * étrangère, nom généré par Doctrine, identique en production et dans la base construite
     * par les migrations ; vérifié par InstrumentistLockScopeD196Test).
     *
     * La lecture verrouillante (FOR SHARE) DOIT passer par cet index : InnoDB ne pose alors des
     * verrous que sur les entrées de cette personne (et les intervalles d'index qui les
     * bordent), jamais sur les lignes des missions des autres instrumentistes. Sans indication,
     * le choix de l'index dépend des statistiques : sur une table petite ou peu analysée,
     * MySQL parcourait la clé primaire et verrouillait CHAQUE mission lue (y compris celles des
     * autres et les missions libres), d'où des attentes et des erreurs 1205 sans rapport.
     */
    public const MISSION_INSTRUMENTIST_INDEX = 'IDX_9067F23CFF41632';

    /** @var list<InstrumentistCommitmentSource> */
    private readonly array $sources;

    /**
     * @param iterable<InstrumentistCommitmentSource> $sources
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        #[AutowireIterator(InstrumentistCommitmentSource::TAG)]
        iterable $sources = [],
    ) {
        $this->sources = $sources instanceof \Traversable ? iterator_to_array($sources, false) : array_values($sources);
    }

    public static function isBlockingStatus(?MissionStatus $status): bool
    {
        return $status !== null && in_array($status, self::BLOCKING_MISSION_STATUSES, true);
    }

    /** Does $mission block its instrumentist's interval (B01-4)? */
    public static function blocksInstrumentist(Mission $mission): bool
    {
        return $mission->getInstrumentist() !== null && self::isBlockingStatus($mission->getStatus());
    }

    public function hasCommitmentSources(): bool
    {
        return $this->sources !== [];
    }

    /**
     * Missions of these instrumentists overlapping [$startAt, $endAt) with a blocking status,
     * on every site. One DQL query. Plain (non-locking) read: for display, batch evaluation
     * and pre-checks — a mutation re-reads under InstrumentistScheduleLock with
     * lockedOverlappingMissions().
     *
     * @param array<User|int> $instrumentists
     * @param int[]  $excludeMissionIds
     * @return Mission[]
     */
    public function overlappingMissions(array $instrumentists, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt, array $excludeMissionIds = []): array
    {
        if ($instrumentists === []) {
            return [];
        }

        $excludeMissionIds = array_values(array_filter($excludeMissionIds, static fn ($id) => $id !== null && $id > 0));

        $query = $this->em->createQuery(
            'SELECT m FROM App\Entity\Mission m
             WHERE m.instrumentist IN (:instrumentists)
               AND m.startAt < :endAt AND m.endAt > :startAt
               AND m.status IN (:blocking)'
            . ($excludeMissionIds !== [] ? ' AND m.id NOT IN (:excluded)' : '')
        )
            ->setParameter('instrumentists', array_values($instrumentists))
            // Mission.startAt/endAt are business datetimes (Europe/Brussels, D-066).
            ->setParameter('startAt', $startAt, BusinessDateTimeImmutableType::NAME)
            ->setParameter('endAt', $endAt, BusinessDateTimeImmutableType::NAME)
            ->setParameter('blocking', self::BLOCKING_MISSION_STATUSES);
        if ($excludeMissionIds !== []) {
            $query->setParameter('excluded', $excludeMissionIds);
        }

        $result = $query->getResult();

        return is_array($result) ? $result : [];
    }

    /**
     * Same question as overlappingMissions() for ONE instrumentist, as a LOCKING read
     * (FOR SHARE): it returns the latest committed rows even when the caller's transaction
     * already holds an older read view. Only meaningful inside a transaction that holds
     * InstrumentistScheduleLock on this instrumentist (InstrumentistEngagementGuard).
     *
     * @param int[] $excludeMissionIds
     * @return list<LockedMissionSlot>
     */
    public function lockedOverlappingMissions(int $instrumentistId, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt, array $excludeMissionIds = []): array
    {
        $excludeMissionIds = array_values(array_filter($excludeMissionIds, static fn ($id) => $id !== null && $id > 0)) ?: [0];

        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, surgeon_id, site_id, type, start_at, end_at, status, planning_version_id
               FROM mission FORCE INDEX (' . self::MISSION_INSTRUMENTIST_INDEX . ')
              WHERE instrumentist_id = ? AND start_at < ? AND end_at > ? AND status IN (?) AND id NOT IN (?)
              FOR SHARE',
            [
                $instrumentistId,
                self::toBusiness($endAt),
                self::toBusiness($startAt),
                array_map(static fn (MissionStatus $s) => $s->value, self::BLOCKING_MISSION_STATUSES),
                $excludeMissionIds,
            ],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING, ArrayParameterType::INTEGER],
        );

        return array_map(static fn (array $row) => new LockedMissionSlot(
            (int) $row['id'],
            $row['surgeon_id'] !== null ? (int) $row['surgeon_id'] : null,
            $row['site_id'] !== null ? (int) $row['site_id'] : null,
            $row['type'] !== null ? MissionType::tryFrom((string) $row['type']) : null,
            self::fromBusiness($row['start_at']),
            self::fromBusiness($row['end_at']),
            MissionStatus::from((string) $row['status']),
            $row['planning_version_id'] !== null ? (int) $row['planning_version_id'] : null,
        ), is_array($rows) ? $rows : []);
    }

    /** Same storage convention as BusinessDateTimeImmutableType (D-066): Brussels wall clock. */
    private static function toBusiness(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE))->format('Y-m-d H:i:s');
    }

    private static function fromBusiness(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $at = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $value, new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE));

        return $at === false ? null : $at;
    }

    /**
     * Non-Mission engagements of these instrumentists overlapping [$startAt, $endAt), from the
     * registered InstrumentistCommitmentSource(s): instrumentistId → commitments. No query
     * when no source is registered (today).
     *
     * @param int[] $instrumentistIds
     * @return array<int, list<InstrumentistCommitment>>
     */
    public function otherCommitments(array $instrumentistIds, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt, bool $locking = false): array
    {
        $instrumentistIds = array_values(array_unique(array_filter(array_map('intval', $instrumentistIds))));
        if ($this->sources === [] || $instrumentistIds === []) {
            return [];
        }

        $byInstrumentist = [];
        foreach ($this->sources as $source) {
            foreach ($source->commitmentsOverlapping($instrumentistIds, $startAt, $endAt, $locking) as $commitment) {
                if ($commitment->overlaps($startAt, $endAt)) {
                    $byInstrumentist[$commitment->instrumentistId][] = $commitment;
                }
            }
        }

        return $byInstrumentist;
    }
}
