<?php

namespace App\Tests\Support;

use App\Entity\Hospital;
use App\Entity\SiteMembership;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * D-196 (B01-5) — an instrumentist works only on the sites a manager affiliated her to, for
 * everyone and on every path (managers' assignments included). Fixtures of tests that are NOT
 * about affiliation affiliate their instrumentists first — exactly what a manager does in the
 * application:
 * - affiliateToSite(): one person, one site (idempotent);
 * - trackInstrumentistForAffiliation() / trackSiteForAffiliation(): every instrumentist the
 *   test creates is affiliated to every site the test creates, whatever the creation order.
 */
trait AffiliatesInstrumentists
{
    /** @var User[] */
    private array $affiliationInstrumentists = [];
    /** @var Hospital[] */
    private array $affiliationSites = [];

    private function affiliateToSite(EntityManagerInterface $em, ?User $user, ?Hospital $site): void
    {
        if ($user === null || $site === null || $user->getId() === null || $site->getId() === null) {
            return;
        }
        if (!in_array('ROLE_INSTRUMENTIST', $user->getRoles(), true)) {
            return;
        }
        $exists = (int) $em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM site_membership WHERE user_id = ? AND site_id = ?',
            [$user->getId(), $site->getId()],
        );
        if ($exists > 0) {
            return;
        }

        $membership = new SiteMembership();
        $membership
            ->setSite($em->contains($site) ? $site : $em->getReference(Hospital::class, $site->getId()))
            ->setUser($em->contains($user) ? $user : $em->getReference(User::class, $user->getId()))
            ->setSiteRole('INSTRUMENTIST');
        if ($em->contains($user)) {
            // The voter and allowedActions read the in-memory collection.
            $user->addSiteMembership($membership);
        }
        $em->persist($membership);
        $em->flush();
    }

    private function trackInstrumentistForAffiliation(EntityManagerInterface $em, User $user): void
    {
        if (!in_array('ROLE_INSTRUMENTIST', $user->getRoles(), true)) {
            return;
        }
        $this->affiliationInstrumentists[] = $user;
        foreach ($this->affiliationSites as $site) {
            $this->affiliateToSite($em, $user, $site);
        }
    }

    private function trackSiteForAffiliation(EntityManagerInterface $em, Hospital $site): void
    {
        $this->affiliationSites[] = $site;
        foreach ($this->affiliationInstrumentists as $user) {
            $this->affiliateToSite($em, $user, $site);
        }
    }
}
