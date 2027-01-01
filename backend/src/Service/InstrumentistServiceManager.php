<?php

namespace App\Service;

use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Dto\Request\AddInstrumentistSiteMembershipRequest;
use App\Dto\Request\CreateInstrumentistRequest;
use App\Dto\Request\UpdateInstrumentistRatesRequest;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\SiteMembership;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class InstrumentistServiceManager
{
    private const INVITATION_TTL_HOURS = 48;
    private const SITE_ROLE_INSTRUMENTIST = 'INSTRUMENTIST';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly ?UserAuditService $userAudit = null,
        private readonly ?\Symfony\Bundle\SecurityBundle\Security $security = null,
        // D-196 (B01-2) — alerts on her future engagements; always autowired.
        private readonly ?\App\Service\Availability\InstrumentistAuthorizationChangeReaction $authorizationReaction = null,
    ) {
    }

    public function createInstrumentist(CreateInstrumentistRequest $dto): User
    {
        $email = mb_strtolower(trim((string) $dto->email));
        if ($email === '') {
            throw new BadRequestHttpException('Email is required');
        }

        if ($this->users->findOneByEmailInsensitive($email) !== null) {
            throw new ConflictHttpException('Cette adresse e-mail est déjà utilisée.');
        }

        $siteIds = array_values(array_unique($dto->siteIds));
        if (count($siteIds) === 0) {
            throw new BadRequestHttpException('At least one site is required');
        }

        $sites = [];
        foreach ($siteIds as $siteId) {
            $site = $this->em->find(Hospital::class, $siteId);
            if (!$site instanceof Hospital) {
                throw new NotFoundHttpException(sprintf('Site not found: %d', $siteId));
            }
            $sites[] = $site;
        }

        $firstname = $this->normalizeNullableString($dto->firstname);
        $lastname = $this->normalizeNullableString($dto->lastname);

        $user = new User();
        $user
            ->setEmail($email)
            ->setFirstname($firstname)
            ->setLastname($lastname)
            ->setRoles(['ROLE_INSTRUMENTIST'])
            ->setPassword(null)
            ->setActive(true)
            ->setInvitationToken(bin2hex(random_bytes(32)))
            ->setInvitationExpiresAt(new \DateTimeImmutable(sprintf('+%d hours', self::INVITATION_TTL_HOURS)));

        foreach ($sites as $site) {
            $membership = new SiteMembership();
            $membership
                ->setSite($site)
                ->setUser($user)
                ->setSiteRole(self::SITE_ROLE_INSTRUMENTIST);

            $user->addSiteMembership($membership);
            $this->em->persist($membership);
        }

        $this->em->persist($user);
        $this->audit(static fn (UserAuditService $a, User $actor) => $a->userCreated($actor, $user));
        $this->em->flush();

        return $user;
    }

    public function updateRates(User $instrumentist, UpdateInstrumentistRatesRequest $dto): User
    {
        if ($dto->hourlyRate !== null) {
            $instrumentist->setHourlyRate((string) $dto->hourlyRate);
        }

        if ($dto->consultationFee !== null) {
            $instrumentist->setConsultationFee((string) $dto->consultationFee);
        }

        $this->em->flush();

        return $instrumentist;
    }

    /**
     * @return list<array{
     *     id:int,
     *     title:string,
     *     start:?string,
     *     end:?string,
     *     allDay:bool,
     *     surgeon: array{
     *         id:?int,
     *         firstname:?string,
     *         lastname:?string,
     *         displayName:string
     *     },
     *     site: array{
     *         id:?int,
     *         name:?string
     *     }
     * }>
     */
    public function getPlanning(User $instrumentist, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $missions = $this->em->getRepository(Mission::class)
            ->createQueryBuilder('m')
            ->leftJoin('m.surgeon', 'surgeon')->addSelect('surgeon')
            ->leftJoin('m.site', 'site')->addSelect('site')
            ->andWhere('m.instrumentist = :instrumentist')
            ->andWhere('m.startAt < :to')
            ->andWhere('m.endAt > :from')
            ->setParameter('instrumentist', $instrumentist)
            // D-156 lot 1 — Brussels wall-clock comparison (D-066), see MissionService::list().
            ->setParameter('from', $from, BusinessDateTimeImmutableType::NAME)
            ->setParameter('to', $to, BusinessDateTimeImmutableType::NAME)
            ->orderBy('m.startAt', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(function (Mission $mission): array {
            $title = $this->buildPlanningTitle($mission);

            return [
                'id' => (int) $mission->getId(),
                'title' => $title,
                'start' => $mission->getStartAt()?->format(\DateTimeInterface::ATOM),
                'end' => $mission->getEndAt()?->format(\DateTimeInterface::ATOM),
                'allDay' => false,
                'surgeon' => [
                    'id' => $mission->getSurgeon()?->getId(),
                    'firstname' => $mission->getSurgeon()?->getFirstname(),
                    'lastname' => $mission->getSurgeon()?->getLastname(),
                    'displayName' => $title,
                ],
                'site' => [
                    'id' => $mission->getSite()?->getId(),
                    'name' => $mission->getSite()?->getName(),
                ],
            ];
        }, $missions);
    }

    public function addSiteMembership(User $instrumentist, AddInstrumentistSiteMembershipRequest $dto): SiteMembership
    {
        $site = $this->em->find(Hospital::class, $dto->siteId);
        if (!$site instanceof Hospital) {
            throw new NotFoundHttpException(sprintf('Site not found: %d', $dto->siteId));
        }

        $existingMembership = $this->em->getRepository(SiteMembership::class)->findOneBy([
            'user' => $instrumentist,
            'site' => $site,
        ]);

        if ($existingMembership instanceof SiteMembership) {
            throw new ConflictHttpException('Cette affiliation site existe déjà pour cet instrumentiste.');
        }

        $membership = new SiteMembership();
        $membership
            ->setUser($instrumentist)
            ->setSite($site)
            ->setSiteRole(self::SITE_ROLE_INSTRUMENTIST);

        $instrumentist->addSiteMembership($membership);

        $this->em->persist($membership);
        $this->audit(static fn (UserAuditService $a, User $actor) => $a->userSiteAdded($actor, $instrumentist, (string) $membership->getSite()?->getName()));
        $this->em->flush();

        return $membership;
    }

    public function deleteSiteMembership(User $instrumentist, int $membershipId): void
    {
        $membership = $this->em->find(SiteMembership::class, $membershipId);
        if (!$membership instanceof SiteMembership) {
            throw new NotFoundHttpException('Site membership not found');
        }

        $membershipUser = $membership->getUser();
        if (!$membershipUser instanceof User || $membershipUser->getId() !== $instrumentist->getId()) {
            throw new NotFoundHttpException('Site membership not found');
        }

        if (count($instrumentist->getSiteMemberships()) <= 1) {
            throw new ConflictHttpException('Impossible de retirer le dernier site : une personne doit garder au moins un site.');
        }

        $site = $membership->getSite();
        $instrumentist->removeSiteMembership($membership);
        $this->audit(static fn (UserAuditService $a, User $actor) => $a->userSiteRemoved($actor, $instrumentist, (string) $membership->getSite()?->getName()));
        $this->em->remove($membership);
        $this->em->flush();

        // D-196 (B01-2) — her future engagements there become manager alerts (never cancelled).
        if ($site !== null) {
            $this->authorizationReaction?->onSiteMembershipRemoved($instrumentist, $site);
        }
    }

    public function suspendInstrumentist(User $instrumentist): User
    {
        if (!$instrumentist->isActive()) {
            return $instrumentist;
        }

        $instrumentist->setActive(false);
        $this->audit(static fn (UserAuditService $a, User $actor) => $a->userSuspended($actor, $instrumentist));
        $this->em->flush();

        // D-196 (B01-2) — her future engagements become manager alerts (never cancelled).
        $this->authorizationReaction?->onSuspended($instrumentist);

        return $instrumentist;
    }

    public function activateInstrumentist(User $instrumentist): User
    {
        if ($instrumentist->isActive()) {
            return $instrumentist;
        }

        $instrumentist->setActive(true);
        $this->audit(static fn (UserAuditService $a, User $actor) => $a->userReactivated($actor, $instrumentist));
        $this->em->flush();

        return $instrumentist;
    }

    private function normalizeNullableString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim($value);

        return $normalized === '' ? null : $normalized;
    }

    private function buildPlanningTitle(Mission $mission): string
    {
        $surgeon = $mission->getSurgeon();

        $firstname = $surgeon?->getFirstname();
        $lastname = $surgeon?->getLastname();

        $fullName = trim((string) ($firstname ?? '') . ' ' . (string) ($lastname ?? ''));

        if ($fullName !== '') {
            return $fullName;
        }

        $email = $surgeon?->getEmail();
        if (is_string($email) && $email !== '') {
            return $email;
        }

        return sprintf('Mission #%d', (int) $mission->getId());
    }

    /** H5b (D-132) — the invitation was queued (H5a: traced delivery): its business audit, like the admin screen. */
    public function invitationSent(User $user): void
    {
        $this->audit(static fn (UserAuditService $a, User $actor) => $a->userInvitationSent($actor, $user));
        $this->em->flush();
    }

    /**
     * H5b (D-132) — these screens (instrumentist / surgeon management) wrote no UserAuditEvent,
     * unlike the admin screen (UserAdministrationService): creation, suspension, reactivation
     * and site affiliations happened silently. Same UserAuditEvent as the admin screen, mirrored
     * into activity_event by H1. Optional dependencies for the hand-built unit-test instances.
     *
     * @param callable(UserAuditService, User): void $write
     */
    private function audit(callable $write): void
    {
        $actor = $this->security?->getUser();
        if ($this->userAudit !== null && $actor instanceof User) {
            $write($this->userAudit, $actor);
        }
    }
}
