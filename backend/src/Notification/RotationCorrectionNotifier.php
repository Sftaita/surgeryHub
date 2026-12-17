<?php

namespace App\Notification;

use App\Entity\Mission;
use App\Entity\PlanningVersion;
use App\Entity\User;
use App\Enum\MissionCommunicationSource;
use App\Enum\MissionStatus;
use App\Enum\NotificationEmailPolicy;
use App\Enum\NotificationType;
use App\Service\NotificationService;
use App\Service\NotificationTargetResolver;
use App\Service\PdfService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/**
 * D-197 (BL-123) — ONE recap per person concerned by the rotation correction (journal of
 * app:planning:reconcile-rotation): instrumentists see the missions removed from and added to
 * their planning, surgeons the missions moved or whose instrumentist changed, each with the
 * former and the corrected date, times, site and instrumentist. It says that the planning on
 * SurgicalHub (attached as PDF) replaces the one communicated on 14 December and asks to report
 * any incompatibility quickly.
 *
 * - recaps(): pure — built from the journal only (what was really applied, before / after).
 * - preview(): renders each email to an HTML file, nothing is dispatched.
 * - send(): one NotificationDispatcher intent per person, existing type PLANNING_CHANGE_SUMMARY
 *   (no new persisted value — D-187), email MANDATORY (an explicit one-off manager action, like
 *   a manual planning resend; MAIL_SAFE_MODE still applies), in-app and push per preferences
 *   (R-06). Idempotent: the episode is the plan hash, so a second send() produces nothing.
 *   The corrections themselves notified nobody (notify: false): this recap is the only message.
 */
final class RotationCorrectionNotifier
{
    public const TEMPLATE = 'emails/planning_rotation_correction.html.twig';
    public const PUBLISHED_ON = '14 décembre 2026';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NotificationDispatcher $dispatcher,
        private readonly NotificationService $notificationService,
        private readonly NotificationTargetResolver $targetResolver,
        private readonly PdfService $pdfService,
        private readonly DocumentStore $documents,
        private readonly Environment $twig,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(string:FRONTEND_URL)%')]
        private readonly string $frontendUrl,
    ) {
    }

    /**
     * @param array<string, mixed> $journal
     * @return array<int, array{userId: int, role: string, removed: list<array>, added: list<array>, changed: list<array>, missionIds: int[]}>
     */
    public function recaps(array $journal): array
    {
        $recaps = [];
        $line = static fn (array $action, array $state) => [
            'missionId'      => $action['missionId'],
            'startAt'        => $state['startAt'],
            'endAt'          => $state['endAt'],
            'siteName'       => $action['siteName'],
            'surgeonName'    => $action['surgeonName'],
            'instrumentistName' => $state['instrumentistName'],
        ];
        $slot = static function (int $userId, string $role) use (&$recaps): void {
            $recaps[$userId] ??= ['userId' => $userId, 'role' => $role, 'removed' => [], 'added' => [], 'changed' => [], 'missionIds' => []];
        };

        foreach ($journal['actions'] ?? [] as $a) {
            $before = $a['before'];
            $after  = $a['after'];
            $from   = $before['instrumentistId'];
            $to     = $after['instrumentistId'];

            if ($from !== null) {
                $slot((int) $from, 'INSTRUMENTIST');
                $recaps[(int) $from]['removed'][] = $line($a, $before);
            }
            if ($to !== null) {
                $slot((int) $to, 'INSTRUMENTIST');
                $recaps[(int) $to]['added'][] = $line($a, $after);
                $recaps[(int) $to]['missionIds'][] = (int) $a['missionId'];
            }
            if ($a['surgeonId'] !== null) {
                $slot((int) $a['surgeonId'], 'SURGEON');
                $recaps[(int) $a['surgeonId']]['changed'][] = ['before' => $line($a, $before), 'after' => $line($a, $after), 'type' => $a['type']];
                $recaps[(int) $a['surgeonId']]['missionIds'][] = (int) $a['missionId'];
            }
        }
        foreach ($recaps as &$r) {
            $sort = static fn (array $x, array $y) => ($x['startAt'] ?? $x['after']['startAt']) <=> ($y['startAt'] ?? $y['after']['startAt']);
            usort($r['removed'], $sort);
            usort($r['added'], $sort);
            usort($r['changed'], $sort);
            $r['missionIds'] = array_values(array_unique($r['missionIds']));
        }
        unset($r);
        ksort($recaps);

        return $recaps;
    }

    /**
     * Renders every recap to "<dir>/<userId>-<name>.html" (+ index.txt). Never dispatches.
     *
     * @param array<string, mixed> $journal
     * @return list<string> written files
     */
    public function preview(array $journal, string $dir): array
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $files = [];
        $index = [];
        foreach ($this->recaps($journal) as $recap) {
            $user = $this->em->find(User::class, $recap['userId']);
            if ($user === null) {
                continue;
            }
            [$subject, $context] = $this->content($user, $recap, $journal);
            $file = sprintf('%s/%d-%s.html', rtrim($dir, '/'), $user->getId(), self::slug($user));
            file_put_contents($file, $this->twig->render(self::TEMPLATE, $context));
            $files[] = $file;
            $index[] = sprintf("#%d %s (%s) — sujet : %s — retirées : %d, ajoutées : %d, modifiées : %d",
                $user->getId(), self::name($user), $recap['role'], $subject, count($recap['removed']), count($recap['added']), count($recap['changed']));
        }
        file_put_contents(rtrim($dir, '/') . '/index.txt', implode("\n", $index) . "\n");

        return $files;
    }

    /**
     * @param array<string, mixed> $journal
     * @return array<int, string> userId => outcome
     */
    public function send(array $journal): array
    {
        $outcome = [];
        $version = $this->version($journal);
        foreach ($this->recaps($journal) as $recap) {
            $user = $this->em->find(User::class, $recap['userId']);
            if ($user === null) {
                $outcome[$recap['userId']] = 'utilisateur introuvable';
                continue;
            }
            [$subject, $context] = $this->content($user, $recap, $journal);
            $instrumentist = $recap['role'] === 'INSTRUMENTIST';
            try {
                $dispatch = $this->dispatcher->dispatch(new NotificationIntent(
                    recipient: $user,
                    type: NotificationType::PLANNING_CHANGE_SUMMARY,
                    inAppPayload: [
                        'planningVersionId' => $version?->getId(),
                        'periodLabel'       => $context['periodLabel'],
                        'addedCount'        => count($recap['added']),
                        'removedCount'      => count($recap['removed']),
                        'modifiedCount'     => count($recap['changed']),
                        'correction'        => 'D-197',
                    ],
                    email: new EmailContent(
                        subject: $subject,
                        htmlTemplate: self::TEMPLATE,
                        context: $context,
                        attachments: array_values(array_filter([$this->pdf($user, $instrumentist, $journal)])),
                    ),
                    push: new PushContent(
                        'Votre planning de janvier a été corrigé',
                        'Rotations « une semaine sur deux » corrigées : consultez votre planning à jour.',
                        ['type' => 'PLANNING_CHANGE_SUMMARY', 'url' => $context['planningPath']],
                    ),
                    episodeRef: 'rotation_correction:' . $journal['planHash'],
                    subjectType: $version !== null ? 'PlanningVersion' : null,
                    subjectId: $version?->getId(),
                    emailPolicy: NotificationEmailPolicy::MANDATORY,
                    communicates: $recap['missionIds'] !== [] && ($instrumentist ? $recap['added'] !== [] : true)
                        ? new MissionCommunicationSpec(MissionCommunicationSource::MODIFICATION,
                            $instrumentist ? MissionCommunicationSpec::ROLE_INSTRUMENTIST : MissionCommunicationSpec::ROLE_SURGEON,
                            $recap['missionIds'])
                        : null,
                ));
                $outcome[$recap['userId']] = sprintf('dispatch #%d', $dispatch->getId());
            } catch (\Throwable $e) {
                // One recipient's failure never prevents the next one (logged, never silent).
                $this->logger->error('Rotation correction recap failed', ['recipientId' => $recap['userId'], 'exceptionClass' => $e::class, 'exceptionMessage' => $e->getMessage()]);
                $outcome[$recap['userId']] = 'échec : ' . $e->getMessage();
            }
        }

        return $outcome;
    }

    /**
     * @param array<string, mixed> $recap
     * @param array<string, mixed> $journal
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function content(User $user, array $recap, array $journal): array
    {
        $months = $this->months($journal);
        $path = $this->targetResolver->resolve(NotificationType::PLANNING_CHANGE_SUMMARY, null, $user);
        $subject = sprintf('Correction de votre planning de %s — rotations « une semaine sur deux »', $months);

        return [$subject, [
            'recipient'     => $user,
            'recipientName' => $user->getFirstname() ?: self::name($user),
            'role'          => $recap['role'],
            'removed'       => $recap['removed'],
            'added'         => $recap['added'],
            'changed'       => $recap['changed'],
            'periodLabel'   => $months,
            'publishedOn'   => self::PUBLISHED_ON,
            'planningPath'  => $path,
            'missionUrl'    => $path !== null ? rtrim($this->frontendUrl, '/') . $path : null,
            'notificationPreferencesUrl' => $this->notificationService->notificationPreferencesUrl($user),
        ]];
    }

    /** "janvier 2027" — the months of the corrected window. */
    private function months(array $journal): string
    {
        static $fr = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $from = new \DateTimeImmutable($journal['window']['from']);
        $to   = new \DateTimeImmutable($journal['window']['to']);
        $a = $fr[(int) $from->format('n')] . ' ' . $from->format('Y');
        $b = $fr[(int) $to->format('n')] . ' ' . $to->format('Y');

        return $a === $b ? $a : $a . ' – ' . $b;
    }

    private function version(array $journal): ?PlanningVersion
    {
        foreach ($journal['actions'] ?? [] as $a) {
            $version = $this->em->find(Mission::class, $a['missionId'])?->getPlanningVersion();
            if ($version !== null) {
                return $version;
            }
        }

        return null;
    }

    /** The person's corrected planning of the window, as PDF (stored once, attached by reference). */
    private function pdf(User $user, bool $instrumentist, array $journal): ?DocumentReference
    {
        try {
            $from = new \DateTimeImmutable($journal['window']['from']);
            $to   = new \DateTimeImmutable($journal['window']['to']);
            $missions = $this->em->createQueryBuilder()->select('m')->from(Mission::class, 'm')
                ->where($instrumentist ? 'm.instrumentist = :u' : 'm.surgeon = :u')
                ->andWhere('m.startAt >= :from')->andWhere('m.startAt < :to')
                ->andWhere('m.status NOT IN (:gone)')
                ->setParameter('u', $user)->setParameter('from', $from)->setParameter('to', $to->modify('+1 day'))
                ->setParameter('gone', [MissionStatus::CANCELLED, MissionStatus::REJECTED, MissionStatus::DRAFT])
                ->orderBy('m.startAt', 'ASC')->getQuery()->getResult();
            $role = $instrumentist ? PlanningDocumentIdentity::ROLE_INSTRUMENTIST : PlanningDocumentIdentity::ROLE_SURGEON;
            $template = $instrumentist ? 'pdf/planning_instrumentist.html.twig' : 'pdf/planning_surgeon.html.twig';
            $context = [($instrumentist ? 'instrumentist' : 'surgeon') => $user, 'missions' => $missions, 'periodFrom' => $from, 'periodTo' => $to];
            $identity = PlanningDocumentIdentity::personal($role, $user, $from, $to, $missions);
            $filename = sprintf('planning-%s%s-%s-%s-corrige.pdf', $instrumentist ? '' : 'chirurgien-', self::slug($user), $from->format('Y-m-d'), $to->format('Y-m-d'));

            return $this->documents->storeOnce($instrumentist ? 'PLANNING_INSTRUMENTIST' : 'PLANNING_SURGEON', $identity['sourceKey'], $identity['fingerprint'],
                $filename, fn () => $this->pdfService->generateFromTemplate($template, $context));
        } catch (\Throwable $e) {
            // A rendering failure never blocks the recap: logged, sent without the attachment.
            $this->logger->error('Rotation correction PDF failed', ['recipientId' => $user->getId(), 'exceptionMessage' => $e->getMessage()]);

            return null;
        }
    }

    private static function name(User $user): string
    {
        return trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? '')) ?: 'utilisateur ' . $user->getId();
    }

    private static function slug(User $user): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', iconv('UTF-8', 'ASCII//TRANSLIT', self::name($user)) ?: (string) $user->getId()));
    }
}
