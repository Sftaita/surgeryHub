<?php

namespace App\Security\Voter;

use App\Entity\FreePostPreassignment;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * D-194 (lot 04) — an instrumentist reads her own pre-assignments and answers hers only. The managers' side is
 * PlanningVoter::PLANNING_MANAGE. Whether the action is still possible (deadline, state) is the service's business.
 */
final class FreePostPreassignmentVoter extends Voter
{
    public const VIEW_OWN = 'PREASSIGNMENT_VIEW_OWN';
    public const RESPOND = 'PREASSIGNMENT_RESPOND';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return ($attribute === self::VIEW_OWN && $subject === null)
            || ($attribute === self::RESPOND && $subject instanceof FreePostPreassignment);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || !$user->isActive() || !in_array('ROLE_INSTRUMENTIST', $user->getRoles(), true)) {
            return false;
        }

        return !$subject instanceof FreePostPreassignment || $subject->getInstrumentist()->getId() === $user->getId();
    }
}
