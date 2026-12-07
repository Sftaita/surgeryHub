<?php

namespace App\Service\Availability;

use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningAlert;
use App\Entity\User;
use App\Enum\PlanningAlertType;
use App\Message\PlanningAlertRaisedMessage;
use App\Repository\UserRepository;
use App\Service\PlanningAlertService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * D-196 (B01-2) — what happens to an instrumentist's FUTURE engagements when a manager
 * withdraws her right to work: an affiliation to a site removed, or her account suspended.
 *
 * Never a cancellation, never an unassignment: one non-blocking PlanningAlert per engaged
 * mission (still to be worked — endAt in the future, blocking status, her as instrumentist),
 * SITE_AFFILIATION_REMOVED / INSTRUMENTIST_INACTIVE, notified to the operational managers
 * through the existing PlanningAlertRaisedMessage circuit. The manager decides (reassign,
 * open to the pool, affiliate again / reactivate). Any NEW assignment is refused anyway by
 * the eligibility rule. Idempotent (createIfNotDuplicate()). Nothing is ever created
 * automatically on the membership side (B01-5).
 */
final class InstrumentistAuthorizationChangeReaction
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PlanningAlertService $alerts,
        private readonly UserRepository $users,
        private readonly MessageBusInterface $bus,
    ) {}

    /** @return list<PlanningAlert> the alerts newly raised */
    public function onSiteMembershipRemoved(User $instrumentist, Hospital $site): array
    {
        return $this->raise($instrumentist, PlanningAlertType::SITE_AFFILIATION_REMOVED, $site);
    }

    /** @return list<PlanningAlert> the alerts newly raised */
    public function onSuspended(User $instrumentist): array
    {
        return $this->raise($instrumentist, PlanningAlertType::INSTRUMENTIST_INACTIVE, null);
    }

    /** @return list<PlanningAlert> */
    private function raise(User $instrumentist, PlanningAlertType $type, ?Hospital $site): array
    {
        if ($instrumentist->getId() === null) {
            return [];
        }

        $qb = $this->em->createQueryBuilder()
            ->select('m')
            ->from(Mission::class, 'm')
            ->where('m.instrumentist = :instrumentist')
            ->andWhere('m.endAt > :now')
            ->andWhere('m.status IN (:blocking)')
            ->setParameter('instrumentist', $instrumentist)
            ->setParameter('now', Clock::get()->now())
            ->setParameter('blocking', InstrumentistCommitmentReader::BLOCKING_MISSION_STATUSES)
            ->orderBy('m.startAt', 'ASC');
        if ($site !== null) {
            $qb->andWhere('m.site = :site')->setParameter('site', $site);
        }

        /** @var Mission[] $missions */
        $missions = $qb->getQuery()->getResult();
        if ($missions === []) {
            return [];
        }

        $name = trim(($instrumentist->getFirstname() ?? '') . ' ' . ($instrumentist->getLastname() ?? '')) ?: (string) $instrumentist->getEmail();
        $raised = [];
        foreach ($missions as $mission) {
            $result = $this->alerts->createIfNotDuplicate($mission, $type, null, [
                'missionId'         => $mission->getId(),
                'instrumentistId'   => $instrumentist->getId(),
                'instrumentistName' => $name,
                'siteId'            => $mission->getSite()?->getId(),
                'siteName'          => $mission->getSite()?->getName(),
            ]);
            if ($result['created']) {
                $raised[] = $result['alert'];
            }
        }
        if ($raised === []) {
            return [];
        }

        $this->em->flush();

        $recipients = array_map(static fn (User $u) => (int) $u->getId(), $this->users->findOperationalManagers());
        foreach ($raised as $alert) {
            $mission = $alert->getMission();
            $this->bus->dispatch(new PlanningAlertRaisedMessage(
                alertId: (int) $alert->getId(),
                alertType: $type->value,
                missionId: (int) $mission->getId(),
                siteId: $mission->getSite()?->getId(),
                siteName: $mission->getSite()?->getName(),
                missionDate: (string) $mission->getStartAt()?->format('Y-m-d'),
                absenceId: null,
                surgeonId: (int) $mission->getSurgeon()?->getId(),
                instrumentistId: $instrumentist->getId(),
                recipientUserIds: $recipients,
                detectedAt: $alert->getDetectedAt()->format(\DateTimeInterface::ATOM),
            ));
        }

        return $raised;
    }
}
