<?php

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    public function findOneByEmailInsensitive(string $email): ?User
    {
        /** @var ?User $user */
        $user = $this->createQueryBuilder('u')
            ->andWhere('LOWER(u.email) = :email')
            ->setParameter('email', mb_strtolower(trim($email)))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    /**
     * @return list<User>
     *
     * NOTE: roles est stocké en JSON. Le LIKE fonctionne généralement sur MySQL car le JSON est comparé comme string.
     * Si un jour ça pose problème, on passera à JSON_CONTAINS via requête native.
     */
    public function findSurgeons(?string $q = null, bool $activeOnly = true): array
    {
        $qb = $this->createQueryBuilder('u')
            ->andWhere('u.roles LIKE :role')
            ->setParameter('role', '%"ROLE_SURGEON"%')
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->addOrderBy('u.email', 'ASC');

        if ($activeOnly) {
            $qb->andWhere('u.active = :active')
               ->setParameter('active', true);
        }

        if ($q !== null && trim($q) !== '') {
            $q = trim($q);
            $qb->andWhere('(LOWER(u.email) LIKE :q OR LOWER(u.firstname) LIKE :q OR LOWER(u.lastname) LIKE :q)')
               ->setParameter('q', '%'.mb_strtolower($q).'%');
        }

        /** @var list<User> $res */
        $res = $qb->getQuery()->getResult();
        return $res;
    }

    /**
     * @return list<User>
     *
     * Chirurgiens actifs affiliés à un site donné, à l'exclusion optionnelle d'un
     * utilisateur (Communication des absences, Lot A/D-114 — collègues du même site que le
     * chirurgien absent). Même style que findInstrumentists() (innerJoin sur
     * siteMemberships), pas de nouveau repository dédié.
     */
    public function findSurgeonsAffiliatedToSite(int $siteId, ?int $excludeUserId = null, bool $activeOnly = true): array
    {
        $qb = $this->createQueryBuilder('u')
            ->innerJoin('u.siteMemberships', 'sm')
            ->andWhere('sm.site = :siteId')
            ->andWhere('u.roles LIKE :role')
            ->setParameter('siteId', $siteId)
            ->setParameter('role', '%"ROLE_SURGEON"%')
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->addOrderBy('u.email', 'ASC');

        if ($activeOnly) {
            $qb->andWhere('u.active = :active')
               ->setParameter('active', true);
        }

        if ($excludeUserId !== null) {
            $qb->andWhere('u.id != :excludeUserId')
               ->setParameter('excludeUserId', $excludeUserId);
        }

        /** @var list<User> $res */
        $res = $qb->getQuery()->getResult();
        return $res;
    }

    public function findSurgeonById(int $id): ?User
    {
        return $this->createQueryBuilder('u')
            ->leftJoin('u.siteMemberships', 'sm')->addSelect('sm')
            ->leftJoin('sm.site', 'site')->addSelect('site')
            ->andWhere('u.id = :id')
            ->andWhere('u.roles LIKE :role')
            ->setParameter('id', $id)
            ->setParameter('role', '%"ROLE_SURGEON"%')
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<User>
     *
     * Liste des instrumentistes, triée par nom/prénom/email.
     * Filtres optionnels sur "search", "active" et "siteId".
     *
     * NOTE: roles est stocké en JSON. Le LIKE fonctionne généralement sur MySQL car le JSON est comparé comme string.
     * Si un jour ça pose problème, on passera à JSON_CONTAINS via requête native.
     */
    public function findInstrumentists(?string $search = null, ?bool $active = null, ?int $siteId = null): array
    {
        $qb = $this->createQueryBuilder('u')
            ->andWhere('u.roles LIKE :role')
            ->setParameter('role', '%"ROLE_INSTRUMENTIST"%')
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->addOrderBy('u.email', 'ASC');

        if ($active !== null) {
            $qb->andWhere('u.active = :active')
               ->setParameter('active', $active);
        }

        if ($search !== null && trim($search) !== '') {
            $search = trim($search);
            $qb->andWhere('(LOWER(u.email) LIKE :search OR LOWER(u.firstname) LIKE :search OR LOWER(u.lastname) LIKE :search)')
               ->setParameter('search', '%'.mb_strtolower($search).'%');
        }

        if ($siteId !== null) {
            $qb->innerJoin('u.siteMemberships', 'sm')
               ->andWhere('sm.site = :siteId')
               ->setParameter('siteId', $siteId);
        }

        /** @var list<User> $res */
        $res = $qb->getQuery()->getResult();

        return $res;
    }

    public function findInstrumentistById(int $id): ?User
    {
        /** @var ?User $user */
        $user = $this->createQueryBuilder('u')
            ->leftJoin('u.siteMemberships', 'sm')->addSelect('sm')
            ->leftJoin('sm.site', 'site')->addSelect('site')
            ->andWhere('u.id = :id')
            ->andWhere('u.roles LIKE :role')
            ->setParameter('id', $id)
            ->setParameter('role', '%"ROLE_INSTRUMENTIST"%')
            // D-196 — no setMaxResults(1) here: with the fetch-joined memberships it limited the
            // SQL ROWS to one, so an instrumentist affiliated to several sites came back with a
            // single membership and removing any of them was refused as "the last site" (the
            // id is unique: one root entity, all its memberships).
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    public function findInstrumentistByInvitationToken(string $token): ?User
    {
        /** @var ?User $user */
        $user = $this->createQueryBuilder('u')
            ->andWhere('u.invitationToken = :token')
            ->andWhere('u.roles LIKE :role')
            ->setParameter('token', $token)
            ->setParameter('role', '%"ROLE_INSTRUMENTIST"%')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    /**
     * Trouve un utilisateur par son token d'invitation, quel que soit son rôle.
     * Corrige le bug silencieux où les chirurgiens/managers ne pouvaient pas compléter leur compte.
     */
    public function findByInvitationToken(string $token): ?User
    {
        /** @var ?User $user */
        $user = $this->createQueryBuilder('u')
            ->andWhere('u.invitationToken = :token')
            ->setParameter('token', $token)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    /**
     * Liste tous les utilisateurs avec filtres optionnels (pour le module admin).
     *
     * @return list<User>
     */
    public function findAllUsers(
        ?string $search = null,
        ?string $role = null,
        ?bool $active = null,
        ?int $siteId = null,
    ): array {
        $qb = $this->createQueryBuilder('u')
            ->leftJoin('u.siteMemberships', 'sm')->addSelect('sm')
            ->leftJoin('sm.site', 'site')->addSelect('site')
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->addOrderBy('u.email', 'ASC');

        if ($search !== null && trim($search) !== '') {
            $s = mb_strtolower(trim($search));
            $qb->andWhere('(LOWER(u.email) LIKE :s OR LOWER(u.firstname) LIKE :s OR LOWER(u.lastname) LIKE :s)')
               ->setParameter('s', '%'.$s.'%');
        }

        if ($role !== null && $role !== '') {
            $qb->andWhere('u.roles LIKE :role')
               ->setParameter('role', '%"'.$role.'"%');
        }

        if ($active !== null) {
            $qb->andWhere('u.active = :active')
               ->setParameter('active', $active);
        }

        if ($siteId !== null) {
            $qb->andWhere('sm.site = :siteId')
               ->setParameter('siteId', $siteId);
        }

        /** @var list<User> $res */
        $res = $qb->getQuery()->getResult();
        return $res;
    }

    public function findUserById(int $id): ?User
    {
        /** @var ?User $user */
        $user = $this->createQueryBuilder('u')
            ->leftJoin('u.siteMemberships', 'sm')->addSelect('sm')
            ->leftJoin('sm.site', 'site')->addSelect('site')
            ->andWhere('u.id = :id')
            ->setParameter('id', $id)
            // No setMaxResults: SQL LIMIT on a JOIN would silently drop rows and
            // cause incomplete collections (Doctrine hydration needs all JOIN rows).
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    /**
     * Managers + admins globaux (pas liés à un hôpital).
     *
     * @return list<User>
     *
     * NOTE: roles est stocké en JSON. Le LIKE fonctionne généralement sur MySQL car le JSON est comparé comme string.
     */
    public function findManagersAndAdmins(bool $activeOnly = true): array
    {
        $qb = $this->createQueryBuilder('u')
            ->andWhere('(u.roles LIKE :manager OR u.roles LIKE :admin)')
            ->setParameter('manager', '%"ROLE_MANAGER"%')
            ->setParameter('admin', '%"ROLE_ADMIN"%')
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->addOrderBy('u.email', 'ASC');

        if ($activeOnly) {
            $qb->andWhere('u.active = :active')
               ->setParameter('active', true);
        }

        /** @var list<User> $res */
        return $qb->getQuery()->getResult();
    }

    /**
     * D-144 / D-149 — destinataires de toute notification « tous les managers » (escalade
     * d'encodage J+4 depuis D-144 ; absences, catalogue, déclarations, demandes chirurgien,
     * anomalies d'encodage, conflits de planning, refus d'offre depuis D-149).
     *
     * Aucun périmètre de responsabilité manager ↔ site / firme / équipe n'existe dans le
     * modèle (vérifié le 2026-10-11) : tous les managers et admins ont les mêmes droits sur le
     * suivi des encodages. On retient donc les comptes manager/admin ACTIFS, ayant une
     * adresse, à l'exclusion des comptes techniques du domaine réservé
     * `surgicalhub.internal` (compte système, comptes jetables de recette/déploiement —
     * convention documentée dans docs/mail-safe-mode.md). Un utilisateur n'apparaît qu'une
     * fois — dédoublonnage par User, jamais par adresse : deux comptes distincts restent deux
     * destinataires, même si leurs adresses ne diffèrent que par un suffixe « + ». Un compte
     * de test laissé actif hors de ce domaine reste un destinataire : il se désactive.
     *
     * @return list<User>
     */
    public function findOperationalManagers(): array
    {
        $unique = [];
        foreach ($this->findManagersAndAdmins(true) as $user) {
            $email = strtolower(trim((string) $user->getEmail()));
            if ($email === '' || str_ends_with($email, '@' . self::TECHNICAL_ACCOUNT_DOMAIN)) {
                continue;
            }
            $unique[(int) $user->getId()] = $user;
        }

        return array_values($unique);
    }

    /** Domaine réservé aux comptes techniques et jetables (jamais une personne à prévenir). */
    public const TECHNICAL_ACCOUNT_DOMAIN = 'surgicalhub.internal';
}