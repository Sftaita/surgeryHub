<?php

namespace App\Notification;

use App\Entity\AbsenceCommunicationSiteConfig;
use App\Entity\FreePostPreassignment;
use App\Entity\FreeSchedulePost;
use App\Entity\User;
use App\Enum\NotificationType;
use App\Enum\PreassignmentEndReason;
use App\Message\PreassignmentNotificationMessage as Notice;
use App\Repository\UserRepository;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * D-194 (lot 05) — every notification about pre-assignments and about new free posts: one per recipient and per operation,
 * whatever the number of dates. The instrumentist never receives the reason of a release that concerns a surgeon.
 */
final class PreassignmentNotifier
{
    public const INSTRUMENTIST_PATH = '/app/i/preassignments';
    public const MANAGER_PATH = '/app/m/planning/v2?tab=posts';
    public const SURGEON_PATH = ReleasedRoomAvailabilityNotifier::ROOMS_PATH;

    private const MONTHS = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    private const END_LABELS = [
        'ABSENCE' => 'absence enregistrée', 'MEMBERSHIP_REMOVED' => 'affiliation au site retirée', 'ACCOUNT_SUSPENDED' => 'compte suspendu',
        'DATE_CHANGED' => 'date retirée ou horaires modifiés',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly NotificationDispatcher $dispatcher,
        private readonly NotificationService $notifications,
        #[Autowire('%env(string:FRONTEND_URL)%')]
        private readonly string $frontendUrl,
    ) {
    }

    public function preassignment(Notice $message): void
    {
        /** @var list<FreePostPreassignment> $rows */
        $rows = $this->em->getRepository(FreePostPreassignment::class)->findBy(['id' => $message->preassignmentIds], ['id' => 'ASC']);
        if ($rows === []) {
            return;
        }
        $first = $rows[0];
        $person = $first->getInstrumentist();
        $name = self::name($person);
        $many = count($rows) > 1;
        $accepted = array_values(array_filter($rows, static fn ($r) => $r->getRespondedAt() !== null && $r->getStatus()->value !== 'REFUSED'));
        $reason = self::END_LABELS[$first->getEndReason()?->value ?? ''] ?? null;

        $forHer = match ($message->event) {
            Notice::OFFERED => ['Préaffectation proposée', sprintf('%s sur un poste sans chirurgien désigné. Réponse attendue avant le %s.', $many ? count($rows) . ' dates vous sont proposées' : 'Une date vous est proposée', self::deadline($rows))],
            Notice::NO_REPLY => ['Proposition expirée', 'Le délai de réponse est dépassé : cette proposition est close.'],
            Notice::RELEASED_UNRESERVED => ['Vous êtes de nouveau disponible', 'Aucun chirurgien n\'a réservé : votre préaffectation prend fin et vous êtes de nouveau disponible.'],
            Notice::RESERVED_BEFORE_ANSWER => ['Proposition close', 'Cette date a été réservée avant votre réponse : elle ne vous est plus proposée.'],
            Notice::NOT_KEPT => ['Préaffectation non maintenue', 'Cette date a été réservée ; votre préaffectation n\'a pas pu être maintenue.'],
            Notice::MANAGER_RELEASED, Notice::ENDED => ['Préaffectation terminée', $many ? 'Vos préaffectations sur ces dates ont pris fin.' : 'Votre préaffectation sur cette date a pris fin.'],
            default => null,
        };
        $forManagers = match ($message->event) {
            Notice::ANSWERED => [sprintf('Réponse de %s', $name), sprintf('%s a accepté %d date%s et refusé %d.', $name, count($accepted), count($accepted) > 1 ? 's' : '', count($rows) - count($accepted))],
            Notice::NO_REPLY => ['Préaffectation sans réponse', sprintf('%s n\'a pas répondu dans le délai. Les dates restent réservables.', $name)],
            Notice::RELEASED_UNRESERVED => ['Préaffectation libérée', sprintf('%s est libérée, faute de réservation. Les dates restent réservables.', $name)],
            Notice::NOT_KEPT => ['Préaffectation non maintenue', sprintf('%s ne peut pas assurer la date réservée. La mission cherche une instrumentiste.', $name)],
            Notice::WITHDREW => ['Désistement d\'une instrumentiste', $first->getMission() !== null
                ? sprintf('%s s\'est désistée. La réservation du chirurgien est conservée ; la mission est de nouveau proposée.', $name)
                : sprintf('%s s\'est désistée. La date reste réservable.', $name)],
            Notice::ENDED => ['Préaffectation terminée', sprintf('%s n\'est plus préaffectée%s. Les dates non retirées restent réservables.', $name, $reason !== null ? ' : ' . $reason : '')],
            default => null,
        };

        $intents = [];
        $suspended = $first->getEndReason() === PreassignmentEndReason::ACCOUNT_SUSPENDED;
        if ($forHer !== null && !$suspended) {
            $type = $message->event === Notice::OFFERED ? NotificationType::PREASSIGNMENT_OFFERED : NotificationType::PREASSIGNMENT_UPDATED;
            $intents[] = $this->intent($person, $type, $forHer, $rows, self::INSTRUMENTIST_PATH, $message->operationId);
        }
        if ($forManagers !== null) {
            foreach ($this->users->findOperationalManagers() as $manager) {
                $intents[] = $this->intent($manager, NotificationType::PREASSIGNMENT_MANAGER, $forManagers, $rows, self::MANAGER_PATH, $message->operationId);
            }
        }
        foreach ($intents as $intent) {
            $this->dispatcher->dispatch($intent);
        }
    }

    /** D-13 — a new free post, to the surgeons of its site, unless the site turned it off. */
    public function freePostPublished(FreeSchedulePost $post, string $operationId): void
    {
        $site = $post->getSite();
        $config = $this->em->getRepository(AbsenceCommunicationSiteConfig::class)->findOneBy(['site' => $site]);
        if ($site === null || !$post->isActive() || $config?->isAnnounceFreePosts() === false) {
            return;
        }
        $text = ['Nouvelles plages opératoires à réserver', sprintf('%s, de %s à %s. Réservez vos dates dans « Salles disponibles ».', $post->getTitle(), $post->getStartTime()->format('H\hi'), $post->getEndTime()->format('H\hi'))];
        foreach ($this->users->findSurgeonsAffiliatedToSite((int) $site->getId(), activeOnly: true) as $surgeon) {
            $this->dispatcher->dispatch($this->build($surgeon, NotificationType::FREE_POST_PUBLISHED, $text, [], self::SURGEON_PATH, $operationId, 'FreeSchedulePost', (int) $post->getId(), ['freePostId' => $post->getId(), 'siteName' => $site->getName()]));
        }
    }

    /**
     * @param array{0: string, 1: string} $text
     * @param list<FreePostPreassignment> $rows
     */
    private function intent(User $recipient, NotificationType $type, array $text, array $rows, string $path, string $operationId): NotificationIntent
    {
        $dates = array_map(static function (FreePostPreassignment $r): string {
            $slot = $r->getOccurrence();

            return sprintf('%s, %s–%s', self::day($slot->getOccurrenceDate()), $slot->getStartTime()?->format('H\hi'), $slot->getEndTime()?->format('H\hi'));
        }, $rows);
        $post = $rows[0]->getOccurrence()->getFreePost();

        return $this->build($recipient, $type, $text, $dates, $path, $operationId, 'FreePostPreassignment', (int) $rows[0]->getId(), [
            'preassignmentIds' => array_map(static fn (FreePostPreassignment $r) => (int) $r->getId(), $rows),
            'freePostId'       => $post?->getId(),
            'freePostTitle'    => $post?->getTitle(),
            'siteName'         => $rows[0]->getOccurrence()->getSite()?->getName(),
        ]);
    }

    /**
     * @param array{0: string, 1: string} $text
     * @param list<string> $dates
     * @param array<string, mixed> $payload
     */
    private function build(User $recipient, NotificationType $type, array $text, array $dates, string $path, string $operationId, string $subject, int $subjectId, array $payload): NotificationIntent
    {
        [$title, $sentence] = $text;
        $url = rtrim($this->frontendUrl, '/') . $path;
        $where = $payload['siteName'] ?? null;

        return new NotificationIntent(
            recipient: $recipient,
            type: $type,
            inAppPayload: $payload + ['title' => $title, 'sentence' => $sentence, 'dates' => $dates],
            email: new EmailContent(
                subject: 'SurgicalHub — ' . $title,
                htmlTemplate: 'emails/preassignment_notice.html.twig',
                context: [
                    'greeting' => $this->notifications->greetingFor($recipient),
                    'title'    => $title, 'sentence' => $sentence, 'dates' => $dates, 'siteName' => $where, 'actionUrl' => $url,
                    'notificationPreferencesUrl' => $this->notifications->notificationPreferencesUrl($recipient),
                ],
            ),
            push: new PushContent($title, implode("\n", array_filter([$where, $sentence])), ['type' => $type->value, 'url' => $path]),
            episodeRef: 'preassignment:' . $operationId,
            subjectType: $subject,
            subjectId: $subjectId,
        );
    }

    /** @param list<FreePostPreassignment> $rows the earliest deadline, in Brussels time */
    private static function deadline(array $rows): string
    {
        $first = min(array_map(static fn (FreePostPreassignment $r) => $r->getRespondBy(), $rows))->setTimezone(new \DateTimeZone('Europe/Brussels'));

        return self::day($first) . ' à ' . $first->format('H\hi');
    }

    private static function day(\DateTimeImmutable $day): string
    {
        return sprintf('%d %s %s', (int) $day->format('j'), self::MONTHS[(int) $day->format('n')], $day->format('Y'));
    }

    private static function name(User $user): string
    {
        return trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? '')) ?: (string) $user->getEmail();
    }
}
