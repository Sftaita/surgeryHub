<?php

namespace App\Service\Availability;

use App\Entity\Hospital;
use App\Entity\User;

/**
 * D-196 (B01-5) — in-memory form of THE affiliation rule (MissionEligibilityService::
 * hasSiteMembership() is the query form): a person works on a site only if a manager
 * affiliated her to it (SiteMembership), whatever her employment type. For the readers that
 * already hold the user's memberships (voter, allowedActions) — never a second rule.
 */
final class SiteAffiliation
{
    public static function isAffiliated(User $person, ?Hospital $site): bool
    {
        $siteId = $site?->getId();
        if ($siteId === null) {
            return false;
        }

        foreach ($person->getSiteMemberships() as $membership) {
            if ($membership->getSite()?->getId() === $siteId) {
                return true;
            }
        }

        return false;
    }
}
