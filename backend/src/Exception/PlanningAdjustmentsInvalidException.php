<?php

namespace App\Exception;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * D-198 — the construction editor's save carries at least one adjustment (modification, addition)
 * that cannot be applied as asked. Nothing at all was saved: an adjustment is never dropped
 * silently, the manager resolves each listed line and saves again.
 */
final class PlanningAdjustmentsInvalidException extends ConflictHttpException
{
    /**
     * @param list<array<string, mixed>> $lines      composed lines carrying a blocking issue
     * @param list<array<string, mixed>> $unresolved adjustments whose line no longer exists
     */
    public function __construct(private readonly array $lines, private readonly array $unresolved = [])
    {
        $count = count($lines) + count($unresolved);
        parent::__construct(sprintf(
            $count > 1 ? '%d ajustements sont à corriger : rien n\'a été enregistré.' : '%d ajustement est à corriger : rien n\'a été enregistré.',
            $count,
        ));
    }

    /** @return list<array{lineKey: ?string, date: ?string, issues: list<array<string, mixed>>}> */
    public function getInvalidLines(): array
    {
        return array_map(static fn (array $l) => [
            'lineKey' => $l['lineKey'] ?? null,
            'date'    => $l['date'] ?? null,
            'issues'  => array_values($l['issues'] ?? []),
        ], $this->lines);
    }

    /** @return list<array<string, mixed>> */
    public function getUnresolved(): array
    {
        return $this->unresolved;
    }
}
