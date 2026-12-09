<?php

namespace App\Exception;

use App\Enum\EligibilityReason;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Thrown whenever an assign/reassign/schedule-change would put an ineligible
 * instrumentist (ABSENT, SCHEDULE_CONFLICT, INACTIVE, NO_SITE_MEMBERSHIP — D-101) on a
 * Mission. Mapped to error.code = 'INSTRUMENTIST_INCOMPATIBLE' by ApiExceptionSubscriber;
 * error.violations carries one entry per failing EligibilityReason (raw enum value, e.g.
 * "ABSENT") so the frontend can render the exact reason(s) without re-deriving them.
 */
class InstrumentistIneligibleException extends ConflictHttpException
{
    /**
     * D-196 Révision 3 — $conflict: the engagement that makes SCHEDULE_CONFLICT (surgeon,
     * site, times — ScheduleConflictDetail::toArray()), so every refusal names it exactly;
     * $planningLine: the planning line refused, when a batch (Mode Modification) is applied.
     *
     * @param EligibilityReason[] $reasons
     * @param array<string, mixed>|null $conflict
     * @param array<string, mixed>|null $planningLine
     */
    public function __construct(
        private readonly array $reasons,
        private readonly ?array $conflict = null,
        private readonly ?array $planningLine = null,
    ) {
        $labels = array_map(static fn (EligibilityReason $r) => $r->label(), $reasons);
        $message = 'Instrumentiste non éligible : ' . implode(', ', $labels);
        if ($conflict !== null && in_array(EligibilityReason::SCHEDULE_CONFLICT, $reasons, true)) {
            $message .= ' — déjà engagée ' . self::describe($conflict);
        }
        if ($planningLine !== null) {
            $message = sprintf('Ligne du %s %s–%s%s : %s', $planningLine['dateLabel'] ?? '?', $planningLine['startTime'] ?? '?', $planningLine['endTime'] ?? '?',
                isset($planningLine['surgeonName']) && $planningLine['surgeonName'] !== '' ? ' (Dr ' . $planningLine['surgeonName'] . ')' : '', $message);
        }
        parent::__construct($message);
    }

    /** @param array<string, mixed> $c */
    private static function describe(array $c): string
    {
        $tz = new \DateTimeZone('Europe/Brussels');
        $time = static fn ($iso) => is_string($iso) ? (new \DateTimeImmutable($iso))->setTimezone($tz)->format('H:i') : '?';
        $who = isset($c['surgeonName']) && $c['surgeonName'] !== null ? 'avec le Dr ' . $c['surgeonName'] : 'sur une autre mission';
        $site = isset($c['siteName']) && $c['siteName'] !== null ? ' à ' . $c['siteName'] : '';
        $day = is_string($c['startAt'] ?? null) ? ' le ' . (new \DateTimeImmutable($c['startAt']))->setTimezone($tz)->format('d/m') : '';

        return sprintf('%s%s%s de %s à %s', $who, $site, $day, $time($c['startAt'] ?? null), $time($c['endAt'] ?? null));
    }

    /** @return array<string, mixed>|null */
    public function getConflict(): ?array
    {
        return $this->conflict;
    }

    /** @return array<string, mixed>|null */
    public function getPlanningLine(): ?array
    {
        return $this->planningLine;
    }

    /** The same refusal, located on a planning line (Mode Modification batch). */
    public function onLine(array $line): self
    {
        return new self($this->reasons, $this->conflict, $line);
    }

    /** @return EligibilityReason[] */
    public function getReasons(): array
    {
        return $this->reasons;
    }
}
