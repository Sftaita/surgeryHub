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
 *
 * BL-138 — the same reaction for a SURGEON whose affiliation to a site is removed: his future
 * engagements there (missions he operates, rooms he reserved included) become
 * SURGEON_UNAFFILIATED alerts through the same circuit. Nothing is cancelled, no
 * instrumentist is unassigned; any NEW reservation there is refused by ReleasedRoomSlotVoter.
 * Both callers (SurgeonServiceManager, UserAdministrationService) go through
 * onSiteMembershipRemoved(), whatever the person's role.
 */
final class InstrumentistAuthorizationChangeReaction
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PlanningAlertService $alerts,
        private readonly UserRepository $users,
        private readonly MessageBusInterface $bus,
        // D-194 (lot 05) — her pre-assignments on free posts end with the authorization.
        private readonly ?\App\Service\FreePostPreassignmentService $preassignments = null,
    ) {}

    /** @return list<PlanningAlert> the alerts newly raised */
    public function onSiteMembershipRemoved(User $person, Hospital $site): array
    {
        $this->preassignments?->endForPerson($person, \App\Enum\PreassignmentEndReason::MEMBERSHIP_REMOVED, null, $site);

        return [
            ...$this->raise($person, PlanningAlertType::SITE_AFFILIATION_REMOVED, $site, 'instrumentist'),
            ...$this->raise($person, PlanningAlertType::SURGEON_UNAFFILIATED, $site, 'surgeon'),
        ];
    }

    /** @return list<PlanningAlert> the alerts newly raised */
    public function onSuspended(User $instrumentist): array
    {
        $this->preassignments?->endForPerson($instrumentist, \App\Enum\PreassignmentEndReason::ACCOUNT_SUSPENDED, null);

        return $this->raise($instrumentist, PlanningAlertType::INSTRUMENTIST_INACTIVE, null, 'instrumentist');
    }

    /**
     * @param 'instrumentist'|'surgeon' $as the mission field the person holds
     * @return list<PlanningAlert>
     */
    private function raise(User $person, PlanningAlertType $type, ?Hospital $site, string $as): array
    {
        if ($person->getId() === null) {
            return [];
        }

        $qb = $this->em->createQueryBuilder()
            ->select('m')
            ->from(Mission::class, 'm')
            ->where($as === 'surgeon' ? 'm.surgeon = :person' : 'm.instrumentist = :person')
            ->andWhere('m.endAt > :now')
            ->andWhere('m.status IN (:blocking)')
            ->setParameter('person', $person)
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

        $name = trim(($person->getFirstname() ?? '') . ' ' . ($person->getLastname() ?? '')) ?: (string) $person->getEmail();
        $raised = [];
        foreach ($missions as $mission) {
            $result = $this->alerts->createIfNotDuplicate($mission, $type, null, $as === 'surgeon' ? [
                'missionId'       => $mission->getId(),
                'surgeonId'       => $person->getId(),
                'surgeonName'     => $name,
                'instrumentistId' => $mission->getInstrumentist()?->getId(),
                'siteId'          => $mission->getSite()?->getId(),
                'siteName'        => $mission->getSite()?->getName(),
            ] : [
                'missionId'         => $mission->getId(),
                'instrumentistId'   => $person->getId(),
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
                instrumentistId: $mission->getInstrumentist()?->getId(),
                recipientUserIds: $recipients,
                detectedAt: $alert->getDetectedAt()->format(\DateTimeInterface::ATOM),
            ));
        }

        return $raised;
    }
}
