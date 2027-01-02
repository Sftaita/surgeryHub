<?php

namespace App\Service\Availability;

use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Enum\EligibilityReason;
use App\Enum\PreassignmentStatus;
use App\Service\FreeSchedulePostService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * D-194 (lot 04) — an ACCEPTED pre-assignment blocks its instrumentist on every site, like a mission, until her release day.
 * The release day is read here, not only applied by the nightly command: she is free again that day even if it failed.
 */
final class PreassignmentCommitmentSource implements InstrumentistCommitmentSource
{
    public const KIND = 'PREASSIGNMENT';

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function commitmentsOverlapping(array $instrumentistIds, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt, bool $locking): array
    {
        $tz = new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE);
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT p.id, p.instrumentist_id, s.occurrence_date, s.start_time, s.end_time, h.name AS site_name
               FROM free_post_preassignment p FORCE INDEX (idx_preassignment_person_status)
               JOIN released_operating_room_slot s ON s.id = p.occurrence_id
               LEFT JOIN hospital h ON h.id = s.site_id
              WHERE p.instrumentist_id IN (?) AND p.status = ? AND p.release_on > ?
                AND s.occurrence_date BETWEEN ? AND ?' . ($locking ? ' FOR SHARE OF p' : ''),
            [
                array_values($instrumentistIds), PreassignmentStatus::ACCEPTED->value, FreeSchedulePostService::today()->format('Y-m-d'),
                $startAt->setTimezone($tz)->format('Y-m-d'), $endAt->setTimezone($tz)->format('Y-m-d'),
            ],
            [ArrayParameterType::INTEGER],
        );

        return array_map(static fn (array $r) => new InstrumentistCommitment(
            (int) $r['instrumentist_id'],
            new \DateTimeImmutable($r['occurrence_date'] . ' ' . $r['start_time'], $tz),
            new \DateTimeImmutable($r['occurrence_date'] . ' ' . $r['end_time'], $tz),
            EligibilityReason::SCHEDULE_CONFLICT,
            self::KIND,
            (int) $r['id'],
            $r['site_name'],
        ), $rows);
    }
}
