<?php

namespace App\Service;

use App\Entity\Mission;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\SurgeonSchedulePost;
use App\Enum\MissionStatus;
use App\Enum\ReleasedRoomSlotSource;
use App\Enum\ShiftPeriod;
use App\Doctrine\Type\BusinessDateTimeImmutableType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * D-194 (lot 02b) — ce qui occupe encore la salle d'un poste nominatif converti en poste libre : ses
 * missions publiées, jamais annulées par la conversion, et ses salles déjà libérées par une absence.
 * Une de ces dates n'est jamais proposée une seconde fois. Lecture seule.
 */
final class ConvertedPostOccupancy
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Missions publiées (ni brouillon, ni annulée, ni rejetée) à partir de $from, par date du poste.
     * Une mission ajoutée à la main pour le même chirurgien, le même site et la même période compte
     * aussi : dans le doute, la salle est tenue pour occupée. Celle d'un AUTRE poste ne compte pas.
     *
     * @return array<string, Mission>
     */
    public function missionsByDate(SurgeonSchedulePost $post, \DateTimeImmutable $from): array
    {
        $zone = new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE);
        /** @var Mission[] $missions */
        $missions = $this->em->createQueryBuilder()
            ->select('m')->from(Mission::class, 'm')
            ->where('m.status NOT IN (:ignored)')
            ->andWhere('(m.schedulePost = :post AND (m.scheduleOccurrenceDate >= :date OR m.startAt >= :from))
                OR (m.schedulePost IS NULL AND m.surgeon = :surgeon AND m.site = :site AND m.startAt >= :from)')
            ->setParameter('ignored', [MissionStatus::DRAFT, MissionStatus::CANCELLED, MissionStatus::REJECTED])
            ->setParameter('post', $post)
            ->setParameter('surgeon', $post->getSurgeon())
            ->setParameter('site', $post->getSite())
            ->setParameter('date', $from, Types::DATE_IMMUTABLE)
            ->setParameter('from', new \DateTimeImmutable($from->format('Y-m-d') . ' 00:00:00', $zone), BusinessDateTimeImmutableType::NAME)
            ->orderBy('m.startAt', 'ASC')->addOrderBy('m.id', 'ASC')
            ->getQuery()->getResult();

        $byDate = [];
        foreach ($missions as $mission) {
            $start = $mission->getStartAt()?->setTimezone($zone);
            if ($mission->getSchedulePost() === null && $start !== null && !self::inPeriod($post->getPeriod(), (int) $start->format('G'))) {
                continue;
            }
            $date = $mission->getScheduleOccurrenceDate() ?? $start;
            if ($date !== null) {
                $byDate[$date->format('Y-m-d')] ??= $mission;
            }
        }

        return $byDate;
    }

    /**
     * Salles du poste déjà libérées par une absence à partir de $from, par date (proposées ou reprises).
     *
     * @return array<string, ReleasedOperatingRoomSlot>
     */
    public function releasedRoomsByDate(SurgeonSchedulePost $post, \DateTimeImmutable $from): array
    {
        /** @var ReleasedOperatingRoomSlot[] $slots */
        $slots = $this->em->createQueryBuilder()
            ->select('s')->from(ReleasedOperatingRoomSlot::class, 's')
            ->where('s.source = :source')->andWhere('s.postId = :post')->andWhere('s.occurrenceDate >= :from')
            ->setParameter('source', ReleasedRoomSlotSource::ABSENCE_RELEASE)
            ->setParameter('post', $post->getId())
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->getQuery()->getResult();

        $byDate = [];
        foreach ($slots as $slot) {
            $byDate[$slot->getOccurrenceDate()->format('Y-m-d')] = $slot;
        }

        return $byDate;
    }

    private static function inPeriod(ShiftPeriod $period, int $hour): bool
    {
        return match ($period) {
            ShiftPeriod::MATIN => $hour < 12,
            ShiftPeriod::APRES_MIDI => $hour >= 12,
            default => true,
        };
    }
}
