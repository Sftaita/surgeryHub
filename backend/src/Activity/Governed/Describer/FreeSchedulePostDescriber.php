<?php

namespace App\Activity\Governed\Describer;

use App\Activity\ActivityRecord;
use App\Activity\Governed\AbstractGovernedDescriber;
use App\Activity\Governed\FrenchLabels;
use App\Activity\Governed\GovernedChange;
use App\Entity\FreeSchedulePost;
use App\Enum\ActivityEventType;
use App\Enum\FreePostStatus;

/**
 * D-194 — a free recurring post (an operating room available without a designated surgeon): who
 * created it, and who changed what (title, period, hours, dates, recurrence, status), before → after.
 * It never creates a Mission (its occurrences are availabilities in « Salles disponibles »).
 */
final class FreeSchedulePostDescriber extends AbstractGovernedDescriber
{
    public function entityClass(): string
    {
        return FreeSchedulePost::class;
    }

    public function trackedFields(): array
    {
        return [
            'title' => 'Titre', 'site' => 'Site', 'period' => 'Période',
            'startTime' => 'Heure de début', 'endTime' => 'Heure de fin',
            'recurrence.frequency' => 'Fréquence', 'recurrence.interval' => 'Intervalle',
            'recurrence.weekdays' => 'Jours', 'recurrence.monthWeeks' => 'Semaines du mois',
            'recurrence.anchorDate' => 'Date de référence de la rotation',
            'recurrence.weekPattern' => 'Rythme (toutes les semaines, une semaine sur deux)',
            'startDate' => 'Début', 'endDate' => 'Fin', 'status' => 'Statut',
            'releaseLeadDays' => 'Délai de libération de l\'instrumentiste (jours)',
        ];
    }

    public function describe(GovernedChange $c): ?ActivityRecord
    {
        /** @var FreeSchedulePost $post */
        $post  = $c->entity;
        $actor = self::actorName($c);
        $site  = $post->getSite()?->getName() ?? '—';

        [$type, $summary] = match (true) {
            $c->action === GovernedChange::CREATED => [
                ActivityEventType::FREE_SCHEDULE_POST_CREATED,
                sprintf('%s a créé le poste libre « %s » (%s, %s, %s–%s, %s)%s', $actor, $post->getTitle(),
                    FrenchLabels::weekdays($post->getRecurrence()->getWeekdays()),
                    FrenchLabels::PERIODS[$post->getPeriod()->value] ?? $post->getPeriod()->value,
                    $post->getStartTime()->format('H:i'), $post->getEndTime()->format('H:i'), $site,
                    $post->getConvertedFromPost() !== null ? sprintf(', à la suite du poste de %s', $post->getConvertedFromPost()->getSurgeon()?->getDrName() ?? '—') : ''),
            ],
            $c->changed('status') && count($c->changes) === 1 && $post->getStatus() === FreePostStatus::INACTIVE => [
                ActivityEventType::FREE_SCHEDULE_POST_DEACTIVATED,
                sprintf('%s a désactivé le poste libre « %s » (%s)', $actor, $post->getTitle(), $site),
            ],
            $c->changed('status') && count($c->changes) === 1 && $post->getStatus() === FreePostStatus::ACTIVE => [
                ActivityEventType::FREE_SCHEDULE_POST_REACTIVATED,
                sprintf('%s a réactivé le poste libre « %s » (%s)', $actor, $post->getTitle(), $site),
            ],
            default => [
                ActivityEventType::FREE_SCHEDULE_POST_UPDATED,
                sprintf('%s a modifié le poste libre « %s » : %s', $actor, $post->getTitle(), self::diffText($c, null, [
                    'period' => FrenchLabels::PERIODS,
                    'recurrence.frequency' => FrenchLabels::FREQUENCIES,
                ])),
            ],
        };

        return $this->record($type, $c, 'FreeSchedulePost', sprintf('Poste libre #%d — %s', $c->entityId, $post->getTitle()), $summary, [
            'freePostId' => $c->entityId,
            'title'      => $post->getTitle(),
            'siteId'     => $post->getSite()?->getId(),
            'siteName'   => $post->getSite()?->getName(),
            'period'     => $post->getPeriod()->value,
            'weekdays'   => FrenchLabels::weekdays($post->getRecurrence()->getWeekdays()),
        ], siteId: $post->getSite()?->getId());
    }
}
