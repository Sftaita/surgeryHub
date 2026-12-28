<?php

namespace App\Service;

use App\Entity\RecurrenceRule;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * D-197 / D-194 — the single validation of a recurrence written by a manager: frequency, interval,
 * weekdays, explicit weekly pattern (EVERY_WEEK or ALTERNATING — the ISO parities are refused),
 * reference date, and the phase preservation on edit. Shared by the nominative posts
 * (SurgeonSchedulePostService) and the free posts (FreeSchedulePostService), so both write exactly
 * the same rules for the single engine (RecurrenceExpander). Moved unchanged from
 * SurgeonSchedulePostService (D-194, Batch 02). Pure: no database, no clock.
 */
final class RecurrenceRuleBuilder
{
    private const WEEKDAY_NAMES = [1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi', 5 => 'vendredi', 6 => 'samedi', 7 => 'dimanche'];

    /** @param array{frequency?: mixed, interval?: mixed, weekdays?: mixed, anchorDate?: mixed, monthWeeks?: mixed, weekPattern?: mixed} $data */
    public function buildRecurrence(array $data): RecurrenceRule
    {
        $frequency = $data['frequency'] ?? null;
        if (!$frequency instanceof RecurrenceFrequency) {
            throw new BadRequestHttpException('recurrence.frequency est requis (WEEKLY ou MONTHLY).');
        }

        $interval = $data['interval'] ?? 1;
        if (!is_int($interval) || $interval < 1) {
            throw new BadRequestHttpException('recurrence.interval doit être un entier >= 1.');
        }

        $weekdays = $data['weekdays'] ?? [];
        if (!is_array($weekdays) || $weekdays === []) {
            throw new BadRequestHttpException('recurrence.weekdays est requis (au moins un jour 1-7).');
        }
        foreach ($weekdays as $day) {
            if (!is_int($day) || $day < 1 || $day > 7) {
                throw new BadRequestHttpException('recurrence.weekdays doit contenir des entiers entre 1 (lundi) et 7 (dimanche).');
            }
        }

        $weekPattern = $data['weekPattern'] ?? null;
        if ($weekPattern !== null && !$weekPattern instanceof RecurrenceWeekPattern) {
            throw new BadRequestHttpException('recurrence.weekPattern invalide.');
        }
        if ($weekPattern !== null && $frequency !== RecurrenceFrequency::WEEKLY) {
            throw new BadRequestHttpException("recurrence.weekPattern ne s'applique qu'à une récurrence WEEKLY.");
        }

        if ($weekPattern?->isIsoParity()) {
            // D-197 (BL-123) — cancels B00-1 of D-195: the ISO parity is never written again.
            throw new BadRequestHttpException(
                'Les semaines paires / impaires ISO ne sont plus proposées (D-197) : elles inversaient '
                . 'les rotations après une année de 53 semaines. Choisissez « une semaine sur deux » '
                . '(ALTERNATING) avec une date de référence.'
            );
        }

        $anchorDate = $data['anchorDate'] ?? null;
        if (!$anchorDate instanceof \DateTimeImmutable) {
            throw new BadRequestHttpException('recurrence.anchorDate est requis et doit être une date valide.');
        }

        $monthWeeks = $data['monthWeeks'] ?? [];
        if ($frequency === RecurrenceFrequency::MONTHLY) {
            if (!is_array($monthWeeks) || $monthWeeks === []) {
                throw new BadRequestHttpException('recurrence.monthWeeks est requis pour une récurrence MONTHLY (au moins une occurrence 1-5).');
            }
            foreach ($monthWeeks as $week) {
                if (!is_int($week) || $week < 1 || $week > 5) {
                    throw new BadRequestHttpException('recurrence.monthWeeks doit contenir des entiers entre 1 et 5.');
                }
            }
        }

        $rule = new RecurrenceRule();
        $rule->setFrequency($frequency);
        $rule->setInterval($interval);
        $rule->setWeekdays(array_values(array_unique($weekdays)));
        $rule->setAnchorDate($anchorDate);
        $rule->setMonthWeeks($frequency === RecurrenceFrequency::MONTHLY ? array_values(array_unique($monthWeeks)) : []);

        if ($frequency === RecurrenceFrequency::WEEKLY) {
            $this->applyWeekPattern($rule, $weekPattern);
        }

        return $rule;
    }

    /**
     * D-195 / D-197 — every WEEKLY rule written carries an explicit pattern: EVERY_WEEK or
     * ALTERNATING (ISO parities are refused upstream).
     *
     * Without one (a client predating D-195, e.g. a cached PWA): interval 1 = every week,
     * interval ≥ 2 = continuous alternation from the given anchor — exactly what the engine
     * computes for it. D-197 cancels B00-1: the historical presets (anchor 2024-01-01 /
     * 2024-01-08) are NEVER re-read as an ISO parity.
     */
    private function applyWeekPattern(RecurrenceRule $rule, ?RecurrenceWeekPattern $pattern): void
    {
        $pattern ??= $rule->getInterval() <= 1 ? RecurrenceWeekPattern::EVERY_WEEK : RecurrenceWeekPattern::ALTERNATING;

        if ($pattern->isIsoParity()) {
            throw new \LogicException('ISO parities are refused before applyWeekPattern() (D-197).');
        }
        if ($pattern === RecurrenceWeekPattern::EVERY_WEEK && $rule->getInterval() !== 1) {
            throw new BadRequestHttpException('recurrence.interval doit valoir 1 pour une récurrence chaque semaine.');
        }
        if ($pattern === RecurrenceWeekPattern::ALTERNATING && $rule->getInterval() < 2) {
            throw new BadRequestHttpException('recurrence.interval doit être >= 2 pour une alternance (une semaine sur N).');
        }
        $rule->setWeekPattern($pattern);
    }

    /**
     * D-197 — editing a post never re-phases its rotation by accident: an alternation saved
     * with a reference date in the SAME phase as the rule it replaces (the date shown by the
     * form, a historical Monday anchor, any date of the same rotation) keeps the anchor the
     * engine applies today — the historical technical anchor included. Only a date in another
     * phase changes the rotation: an explicit decision of the manager, checked like a new one.
     */
    public function keepPhase(RecurrenceRule $rule, RecurrenceRule $current, bool $checkReferenceDate): RecurrenceRule
    {
        if ($rule->effectiveWeekPattern() !== RecurrenceWeekPattern::ALTERNATING) {
            return $rule;
        }
        $interval = $rule->getInterval();
        $anchor   = RecurrenceWeekPatternClassifier::effectiveAnchor($current);
        if ($current->effectiveWeekPattern() === RecurrenceWeekPattern::ALTERNATING
            && RecurrenceWeekPatternClassifier::effectiveInterval($current) === $interval
            && RecurrenceExpander::sameAlternationPhase($rule->getAnchorDate(), $anchor, $interval)) {
            $kept = clone $rule;
            $kept->setAnchorDate($anchor);

            return $kept;
        }
        if ($checkReferenceDate) {
            $this->assertReferenceDate($rule);
        }

        return $rule;
    }

    /**
     * The reference date is checked when the client asks explicitly for an alternation (the
     * D-197 form always does). A payload without a pattern — a client older than D-195, whose
     * historical presets carry the Monday anchor 2024-01-01 / 2024-01-08 — stays accepted as the
     * continuous alternation it always was (D-197, compatibility).
     */
    public static function explicitPattern(array $recurrence): bool
    {
        return ($recurrence['weekPattern'] ?? null) !== null;
    }

    /**
     * D-197 — the reference date of an alternation is a date on which the post is actually
     * scheduled: one of its days (the rotation is counted from that date, independently of the
     * validity start date, which may come before or after it). Checked for an explicit
     * ALTERNATING request (explicitPattern()).
     */
    public function assertReferenceDate(RecurrenceRule $rule): void
    {
        if ($rule->effectiveWeekPattern() !== RecurrenceWeekPattern::ALTERNATING) {
            return;
        }
        $anchor = $rule->getAnchorDate();
        if (!in_array((int) $anchor->format('N'), $rule->getWeekdays(), true)) {
            $days = array_map(static fn (int $d) => self::WEEKDAY_NAMES[$d] ?? (string) $d, $rule->getWeekdays());
            throw new BadRequestHttpException(sprintf(
                'La date de référence de la rotation (%s %s) doit être un jour où le poste est prévu (%s).',
                self::WEEKDAY_NAMES[(int) $anchor->format('N')], $anchor->format('d/m/Y'), implode(', ', $days),
            ));
        }
    }
}
