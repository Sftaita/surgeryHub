<?php

namespace App\Notification;

use App\Entity\Mission;
use App\Entity\NotificationDispatch;
use App\Entity\PlanningDeployment;
use App\Entity\PlanningVersion;
use App\Entity\User;
use App\Enum\MissionCommunicationSource;
use App\Enum\MissionStatus;
use App\Enum\NotificationEmailPolicy;
use App\Enum\NotificationType;
use App\Enum\OutboundNotificationChannel;
use App\Exception\RotationReconciliationException;
use App\Service\NotificationService;
use App\Service\NotificationTargetResolver;
use App\Service\PdfService;
use App\Service\RotationReconciliationService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/**
 * D-197 (BL-123) and BL-124 — the ONE message each person receives about the correction of the
 * planning published on 14 December (journal of app:planning:reconcile-rotation, plus the
 * deployment whose PDFs are replaced). A person in several groups receives a single message
 * holding every section that concerns her:
 *
 *   A  her planning changed (rotation correction): instrumentists see the missions removed from
 *      and added to their planning, surgeons the missions moved or whose instrumentist changed,
 *      each with the former and the corrected date, times, site and instrumentist;
 *   B  she received a personal PDF of the replaced deployment: its hours were shown one hour
 *      early (BL-124) — her dates and assignments are unchanged;
 *   C  an OPEN mission proposed to her in the pool was assigned by the correction: it is no
 *      longer available;
 *   M  the manager who deployed: the summary of every correction and of who is informed, with
 *      the corrected global PDF.
 *
 * Everyone who received a PDF of the replaced deployment (A, B, M) gets the corrected one, which
 * "annule et remplace" the PDF of 14 December.
 *
 * - plan(): who receives what — pure reading, nothing written.
 * - preview(): renders every email (HTML) and its PDF to files — nothing stored, nothing sent.
 * - send(): refused unless every correction of the journal is in place (never before the apply,
 *   never after a revert); then one NotificationDispatcher intent per person, existing type
 *   PLANNING_CHANGE_SUMMARY (no new persisted value — D-187), email MANDATORY (critical
 *   operational communication, ADR D-197; MAIL_SAFE_MODE still applies), in-app and push per
 *   preferences (R-06). Idempotent: one episode per plan hash, so a second send() produces
 *   nothing. The corrections themselves notified nobody (notify: false).
 */
final class RotationCorrectionNotifier
{
    public const TEMPLATE = 'emails/planning_rotation_correction.html.twig';
    public const PUBLISHED_ON = '14 décembre 2026';

    public const GROUP_CORRECTED = 'A';
    public const GROUP_PDF_HOURS = 'B';
    public const GROUP_OFFER_WITHDRAWN = 'C';
    public const GROUP_MANAGER = 'M';

    private const ROLE_MANAGER = 'MANAGER';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NotificationDispatcher $dispatcher,
        private readonly NotificationService $notificationService,
        private readonly NotificationTargetResolver $targetResolver,
        private readonly PdfService $pdfService,
        private readonly DocumentStore $documents,
        private readonly RotationReconciliationService $reconciliation,
        private readonly Environment $twig,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(string:FRONTEND_URL)%')]
        private readonly string $frontendUrl,
    ) {
    }

    /**
     * The corrections of the journal, per person (group A only) — what the dry run announces.
     *
     * @param array<string, mixed> $journal
     * @return array<int, array<string, mixed>>
     */
    public function recaps(array $journal): array
    {
        $recaps = [];
        foreach ($journal['actions'] ?? [] as $a) {
            $before = $a['before'];
            $after  = $a['after'];
            $from   = $before['instrumentistId'];
            $to     = $after['instrumentistId'];

            if ($from !== null) {
                self::slot($recaps, (int) $from, 'INSTRUMENTIST', self::GROUP_CORRECTED);
                $recaps[(int) $from]['removed'][] = self::line($a, $before);
            }
            if ($to !== null) {
                self::slot($recaps, (int) $to, 'INSTRUMENTIST', self::GROUP_CORRECTED);
                $recaps[(int) $to]['added'][] = self::line($a, $after);
                $recaps[(int) $to]['missionIds'][] = (int) $a['missionId'];
            }
            if ($a['surgeonId'] !== null) {
                self::slot($recaps, (int) $a['surgeonId'], 'SURGEON', self::GROUP_CORRECTED);
                $recaps[(int) $a['surgeonId']]['changed'][] = self::change($a);
                $recaps[(int) $a['surgeonId']]['missionIds'][] = (int) $a['missionId'];
            }
        }

        return self::sorted($recaps);
    }

    /**
     * Who receives what: corrections (A), the replaced PDFs (B, M), the withdrawn offers (C).
     * One entry per person; $excludedIds are listed apart and never receive anything.
     *
     * @param array<string, mixed> $journal
     * @param int[] $excludedIds
     * @return array{recipients: array<int, array<string, mixed>>, excluded: array<int, array<string, mixed>>, deploymentId: ?int}
     */
    public function plan(array $journal, ?PlanningDeployment $replaced = null, array $excludedIds = []): array
    {
        $recaps = $this->recaps($journal);

        // B / M — everyone who received a PDF of the replaced deployment (dispatcher records).
        if ($replaced !== null) {
            $sent = $this->em->createQueryBuilder()->select('d')->from(NotificationDispatch::class, 'd')
                ->where('d.episodeRef = :episode')->andWhere('d.notificationType IN (:types)')
                ->setParameter('episode', 'deployment:' . $replaced->getId())
                ->setParameter('types', [NotificationType::PLANNING_DEPLOYED_INSTRUMENTIST->value, NotificationType::PLANNING_DEPLOYED_SURGEON->value, NotificationType::PLANNING_DEPLOYED_MANAGER->value])
                ->getQuery()->getResult();
            foreach ($sent as $dispatch) {
                $userId = $dispatch->getRecipient()?->getId();
                if ($userId === null) {
                    continue;
                }
                $role = match ($dispatch->getNotificationType()) {
                    NotificationType::PLANNING_DEPLOYED_INSTRUMENTIST->value => 'INSTRUMENTIST',
                    NotificationType::PLANNING_DEPLOYED_SURGEON->value => 'SURGEON',
                    default => self::ROLE_MANAGER,
                };
                $group = $role === self::ROLE_MANAGER ? self::GROUP_MANAGER : self::GROUP_PDF_HOURS;
                if ($role !== self::ROLE_MANAGER && isset($recaps[$userId]) && in_array(self::GROUP_CORRECTED, $recaps[$userId]['groups'], true)) {
                    $recaps[$userId]['pdfReplaced'] = true; // A: the corrections already say it all, plus the hours

                    continue;
                }
                self::slot($recaps, (int) $userId, $role, $group);
                $recaps[$userId]['pdfReplaced'] = true;
                if ($role === self::ROLE_MANAGER) {
                    $recaps[$userId]['corrections'] = array_map(static fn (array $a) => self::change($a), $journal['actions'] ?? []);
                }
            }
        }

        // C — an OPEN mission the correction assigned is no longer available to those it was proposed to.
        foreach ($journal['actions'] ?? [] as $a) {
            if (($a['before']['status'] ?? null) !== MissionStatus::OPEN->value || $a['after']['instrumentistId'] === null) {
                continue;
            }
            foreach ($a['poolSolicitedIds'] ?? [] as $userId) {
                if ((int) $userId === (int) $a['after']['instrumentistId']) {
                    continue; // the mission is now hers: told by her own recap (A)
                }
                self::slot($recaps, (int) $userId, 'INSTRUMENTIST', self::GROUP_OFFER_WITHDRAWN);
                $recaps[(int) $userId]['withdrawn'][] = self::line($a, $a['before']);
            }
        }

        $recaps = self::sorted($recaps);
        $excluded = array_intersect_key($recaps, array_flip(array_map('intval', $excludedIds)));

        return [
            'recipients'   => array_diff_key($recaps, $excluded),
            'excluded'     => $excluded,
            'deploymentId' => $replaced?->getId(),
        ];
    }

    /**
     * Renders every email to "<dir>/<userId>-<name>.html" and its PDF to "<dir>/<userId>-<name>.pdf"
     * (+ index.txt). Nothing is stored, nothing is dispatched.
     *
     * @param array<string, mixed> $journal
     * @param int[] $excludedIds
     * @return list<string> written files
     */
    public function preview(array $journal, string $dir, ?PlanningDeployment $replaced = null, array $excludedIds = []): array
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $plan = $this->plan($journal, $replaced, $excludedIds);
        $files = [];
        $index = [];
        foreach ($plan['recipients'] as $recap) {
            $user = $this->em->find(User::class, $recap['userId']);
            if ($user === null) {
                continue;
            }
            [$subject, $context] = $this->content($user, $recap, $journal, $plan, $replaced);
            $base = sprintf('%s/%d-%s', rtrim($dir, '/'), $user->getId(), self::slug($user));
            file_put_contents($base . '.html', $this->twig->render(self::TEMPLATE, $context));
            $files[] = $base . '.html';
            $pdf = $this->pdfSpec($user, $recap, $journal, $replaced);
            if ($pdf !== null) {
                file_put_contents($base . '.pdf', $this->pdfService->generateFromTemplate($pdf['template'], $pdf['context']));
                $files[] = $base . '.pdf';
            }
            $index[] = sprintf('#%d %s (%s) — groupes %s — sujet : %s — retirées %d, ajoutées %d, modifiées %d, plus disponibles %d — PDF : %s',
                $user->getId(), self::name($user), $recap['role'], implode('+', $recap['groups']), $subject,
                count($recap['removed']), count($recap['added']), count($recap['changed']) + count($recap['corrections']), count($recap['withdrawn']),
                $pdf !== null ? $pdf['filename'] : 'aucun');
        }
        foreach ($plan['excluded'] as $recap) {
            $index[] = sprintf('#%d EXCLU (aucun envoi) — groupes %s', $recap['userId'], implode('+', $recap['groups']));
        }
        file_put_contents(rtrim($dir, '/') . '/index.txt', implode("\n", $index) . "\n");

        return $files;
    }

    /**
     * @param array<string, mixed> $journal
     * @param int[] $excludedIds
     * @return array<int, array{groups: string, outcome: string}> userId => outcome
     * @throws RotationReconciliationException a correction of the journal is not in place: nothing is sent
     */
    public function send(array $journal, ?PlanningDeployment $replaced = null, array $excludedIds = []): array
    {
        $notApplied = $this->reconciliation->notApplied($journal);
        if ($notApplied !== []) {
            throw new RotationReconciliationException("Aucun envoi : les corrections du journal ne sont pas toutes en place.\n- " . implode("\n- ", $notApplied));
        }

        $plan = $this->plan($journal, $replaced, $excludedIds);
        $version = $this->version($journal);
        $outcome = [];
        foreach ($plan['recipients'] as $recap) {
            $groups = implode('+', $recap['groups']);
            $user = $this->em->find(User::class, $recap['userId']);
            if ($user === null) {
                $outcome[$recap['userId']] = ['groups' => $groups, 'outcome' => 'utilisateur introuvable'];
                continue;
            }
            [$subject, $context] = $this->content($user, $recap, $journal, $plan, $replaced);
            try {
                $pdf = $this->pdfSpec($user, $recap, $journal, $replaced);
                $dispatch = $this->dispatcher->dispatch(new NotificationIntent(
                    recipient: $user,
                    type: NotificationType::PLANNING_CHANGE_SUMMARY,
                    inAppPayload: [
                        'planningVersionId' => $version?->getId(),
                        'periodLabel'       => $context['periodLabel'],
                        'addedCount'        => count($recap['added']),
                        'removedCount'      => count($recap['removed']),
                        'modifiedCount'     => count($recap['changed']) + count($recap['corrections']),
                        'correction'        => 'D-197',
                        'groups'            => $recap['groups'],
                        'correctionTitle'   => $context['inAppTitle'],
                        'correctionBody'    => $context['inAppBody'],
                    ],
                    email: new EmailContent(
                        subject: $subject,
                        htmlTemplate: self::TEMPLATE,
                        context: $context,
                        attachments: array_values(array_filter([$pdf !== null ? $this->store($pdf, $user) : null])),
                    ),
                    push: new PushContent($context['inAppTitle'], $context['inAppBody'], ['type' => 'PLANNING_CHANGE_SUMMARY', 'url' => $context['planningPath']]),
                    episodeRef: 'rotation_correction:' . $journal['planHash'],
                    subjectType: $version !== null ? 'PlanningVersion' : null,
                    subjectId: $version?->getId(),
                    emailPolicy: NotificationEmailPolicy::MANDATORY,
                    communicates: $this->communicates($recap, $pdf),
                ));
                $outcome[$recap['userId']] = ['groups' => $groups, 'outcome' => sprintf('dispatch #%d (e-mail : %s)', $dispatch->getId(), self::emailStatus($dispatch))];
            } catch (\Throwable $e) {
                // One recipient's failure never prevents the next one (logged, never silent).
                $this->logger->error('Rotation correction recap failed', ['recipientId' => $recap['userId'], 'exceptionClass' => $e::class, 'exceptionMessage' => $e->getMessage()]);
                $outcome[$recap['userId']] = ['groups' => $groups, 'outcome' => 'échec : ' . $e->getMessage()];
            }
        }

        return $outcome;
    }

    /**
     * @param array<string, mixed> $recap
     * @param array<string, mixed> $journal
     * @param array<string, mixed> $plan
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function content(User $user, array $recap, array $journal, array $plan, ?PlanningDeployment $replaced): array
    {
        $period = $this->months($journal);
        $groups = $recap['groups'];
        $manager = $recap['role'] === self::ROLE_MANAGER;
        $corrected = in_array(self::GROUP_CORRECTED, $groups, true);
        $withdrawn = $recap['withdrawn'];
        $path = $manager
            ? $this->targetResolver->resolve(NotificationType::PLANNING_DEPLOYED_MANAGER, null, $user)
            : $this->targetResolver->resolve(NotificationType::PLANNING_CHANGE_SUMMARY, null, $user);

        if ($manager) {
            $subject = sprintf('Correction du planning de %s — récapitulatif et PDF global corrigé', $period);
            $inApp = ['Planning corrigé', sprintf('Planning de %s : %d mission(s) corrigée(s), PDF du %s remplacés.', $period, count($recap['corrections']), self::PUBLISHED_ON)];
        } elseif ($corrected) {
            $subject = sprintf('Correction de votre planning de %s — rotations « une semaine sur deux »', $period);
            $inApp = [sprintf('Votre planning de %s a été corrigé', $period), 'Rotations « une semaine sur deux » corrigées : consultez votre planning à jour.'];
        } elseif ($recap['pdfReplaced']) {
            $subject = sprintf('Planning de %s — PDF corrigé (horaires), il annule et remplace celui du %s', $period, self::PUBLISHED_ON);
            $inApp = ['PDF de votre planning corrigé', sprintf('Les horaires du PDF du %s étaient décalés d\'une heure ; vos dates sont inchangées.', self::PUBLISHED_ON)];
        } else {
            $first = $withdrawn[0] ?? null;
            $subject = count($withdrawn) === 1 && $first !== null
                ? sprintf('Mission du %s — plus disponible', self::longDate($first['startAt']))
                : 'Missions proposées — plus disponibles';
            $inApp = ['Mission plus disponible', count($withdrawn) === 1 && $first !== null
                ? sprintf('La mission du %s qui vous avait été proposée a été pourvue.', self::longDate($first['startAt']))
                : 'Des missions qui vous avaient été proposées ont été pourvues.'];
        }

        return [$subject, [
            'recipient'     => $user,
            'recipientName' => $user->getFirstname() ?: self::name($user),
            'role'          => $recap['role'],
            'groups'        => $groups,
            'corrected'     => $corrected,
            'pdfReplaced'   => $recap['pdfReplaced'],
            'removed'       => $recap['removed'],
            'added'         => $recap['added'],
            'changed'       => $recap['changed'],
            'withdrawn'     => $withdrawn,
            'corrections'   => $recap['corrections'],
            'audience'      => $manager ? $this->audience($plan) : null,
            'periodLabel'   => $period,
            'publishedOn'   => self::PUBLISHED_ON,
            'planningPath'  => $path,
            'missionUrl'    => $path !== null ? rtrim($this->frontendUrl, '/') . $path : null,
            'inAppTitle'    => $inApp[0],
            'inAppBody'     => $inApp[1],
            'notificationPreferencesUrl' => $this->notificationService->notificationPreferencesUrl($user),
        ]];
    }

    /**
     * For the manager: who is informed, by group, and who was deliberately left out.
     *
     * @param array<string, mixed> $plan
     * @return array<string, list<string>>
     */
    private function audience(array $plan): array
    {
        $out = ['A' => [], 'B' => [], 'C' => [], 'excluded' => []];
        foreach ($plan['recipients'] as $recap) {
            $user = $this->em->find(User::class, $recap['userId']);
            foreach (array_intersect($recap['groups'], ['A', 'B', 'C']) as $g) {
                $out[$g][] = $user !== null ? self::name($user) : '#' . $recap['userId'];
            }
        }
        foreach ($plan['excluded'] as $recap) {
            $user = $this->em->find(User::class, $recap['userId']);
            $out['excluded'][] = sprintf('%s (#%d)', $user !== null ? self::name($user) : 'utilisateur', $recap['userId']);
        }

        return $out;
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

    /** "lundi 18 janvier 2027" from an ATOM string in the business timezone. */
    private static function longDate(string $atom): string
    {
        static $days = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
        static $fr = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $d = new \DateTimeImmutable($atom);

        return sprintf('%s %d %s %s', $days[(int) $d->format('w')], (int) $d->format('j'), $fr[(int) $d->format('n')], $d->format('Y'));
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

    /**
     * The PDF that replaces the one of the deployment: the person's published planning of its
     * period and site (exactly what the deployment sent, as it stands now), or for the manager
     * the global planning. Without a replaced deployment: the journal window.
     *
     * @param array<string, mixed> $recap
     * @return array{type: string, template: string, context: array<string, mixed>, filename: string, identity: array{sourceKey: string, fingerprint: string}}|null
     */
    private function pdfSpec(User $user, array $recap, array $journal, ?PlanningDeployment $replaced): ?array
    {
        $manager = $recap['role'] === self::ROLE_MANAGER;
        if (!$recap['pdfReplaced'] && !in_array(self::GROUP_CORRECTED, $recap['groups'], true)) {
            return null; // C only: she received no planning PDF
        }
        $from = $replaced?->getPeriodFrom() ?? new \DateTimeImmutable($journal['window']['from']);
        $to   = $replaced?->getPeriodTo() ?? new \DateTimeImmutable($journal['window']['to']);
        $siteId = $replaced !== null ? $replaced->getSite()?->getId() : null;

        $qb = $this->em->createQueryBuilder()->select('m')->from(Mission::class, 'm')
            ->where('m.startAt >= :from')->andWhere('m.startAt <= :to')->andWhere('m.status IN (:published)')
            ->setParameter('from', $from->setTime(0, 0))->setParameter('to', $to->setTime(23, 59, 59))
            ->setParameter('published', [MissionStatus::OPEN, MissionStatus::ASSIGNED])
            ->orderBy('m.startAt', 'ASC');
        if ($siteId !== null) {
            $qb->andWhere('IDENTITY(m.site) = :site')->setParameter('site', $siteId);
        } elseif (($journal['siteIds'] ?? []) !== []) {
            $qb->andWhere('IDENTITY(m.site) IN (:sites)')->setParameter('sites', $journal['siteIds']);
        }
        if ($manager) {
            $missions = $qb->getQuery()->getResult();

            return [
                'type'     => 'PLANNING_GLOBAL',
                'template' => 'pdf/planning_global.html.twig',
                'context'  => ['missions' => $missions, 'periodFrom' => $from, 'periodTo' => $to],
                'filename' => sprintf('planning-global-%s-%s-corrige.pdf', $from->format('Y-m-d'), $to->format('Y-m-d')),
                'identity' => PlanningDocumentIdentity::global($siteId, $from, $to, $missions),
            ];
        }
        $instrumentist = $recap['role'] === 'INSTRUMENTIST';
        $missions = $qb->andWhere($instrumentist ? 'm.instrumentist = :u' : 'm.surgeon = :u')->setParameter('u', $user)->getQuery()->getResult();

        return [
            'type'     => $instrumentist ? 'PLANNING_INSTRUMENTIST' : 'PLANNING_SURGEON',
            'template' => $instrumentist ? 'pdf/planning_instrumentist.html.twig' : 'pdf/planning_surgeon.html.twig',
            'context'  => [($instrumentist ? 'instrumentist' : 'surgeon') => $user, 'missions' => $missions, 'periodFrom' => $from, 'periodTo' => $to],
            'filename' => sprintf('planning-%s%s-%s-%s-corrige.pdf', $instrumentist ? '' : 'chirurgien-', self::slug($user), $from->format('Y-m-d'), $to->format('Y-m-d')),
            'identity' => PlanningDocumentIdentity::personal($instrumentist ? PlanningDocumentIdentity::ROLE_INSTRUMENTIST : PlanningDocumentIdentity::ROLE_SURGEON, $user, $from, $to, $missions),
            'missionIds' => array_map(static fn (Mission $m) => (int) $m->getId(), $missions),
        ];
    }

    /** Stored once (GeneratedDocument), attached by reference; a rendering failure never blocks the message. */
    private function store(array $pdf, User $user): ?DocumentReference
    {
        try {
            return $this->documents->storeOnce($pdf['type'], $pdf['identity']['sourceKey'], $pdf['identity']['fingerprint'], $pdf['filename'],
                fn () => $this->pdfService->generateFromTemplate($pdf['template'], $pdf['context']));
        } catch (\Throwable $e) {
            $this->logger->error('Rotation correction PDF failed', ['recipientId' => $user->getId(), 'exceptionMessage' => $e->getMessage()]);

            return null;
        }
    }

    /** The missions the message really presents to the person (mission_communication). */
    private function communicates(array $recap, ?array $pdf): ?MissionCommunicationSpec
    {
        if ($recap['role'] === self::ROLE_MANAGER) {
            return null;
        }
        $instrumentist = $recap['role'] === 'INSTRUMENTIST';
        $role = $instrumentist ? MissionCommunicationSpec::ROLE_INSTRUMENTIST : MissionCommunicationSpec::ROLE_SURGEON;
        if (in_array(self::GROUP_CORRECTED, $recap['groups'], true)) {
            return $recap['missionIds'] !== [] && ($instrumentist ? $recap['added'] !== [] : true)
                ? new MissionCommunicationSpec(MissionCommunicationSource::MODIFICATION, $role, $recap['missionIds'])
                : null;
        }
        // B: the corrected PDF presents her unchanged missions again.
        return ($pdf['missionIds'] ?? []) !== [] ? new MissionCommunicationSpec(MissionCommunicationSource::RESEND, $role, $pdf['missionIds']) : null;
    }

    private static function emailStatus(NotificationDispatch $dispatch): string
    {
        foreach ($dispatch->getDeliveries() as $delivery) {
            if ($delivery->getChannel() === OutboundNotificationChannel::EMAIL) {
                return $delivery->getStatus()->value;
            }
        }

        return 'aucun';
    }

    /** @param array<int, array<string, mixed>> $recaps */
    private static function slot(array &$recaps, int $userId, string $role, string $group): void
    {
        $recaps[$userId] ??= ['userId' => $userId, 'role' => $role, 'groups' => [], 'removed' => [], 'added' => [], 'changed' => [],
            'withdrawn' => [], 'corrections' => [], 'missionIds' => [], 'pdfReplaced' => false];
        if (!in_array($group, $recaps[$userId]['groups'], true)) {
            $recaps[$userId]['groups'][] = $group;
        }
    }

    /** @return array<string, mixed> */
    private static function line(array $action, array $state): array
    {
        return [
            'missionId'         => $action['missionId'],
            'startAt'           => $state['startAt'],
            'endAt'             => $state['endAt'],
            'siteName'          => $action['siteName'],
            'surgeonName'       => $action['surgeonName'],
            'instrumentistName' => $state['instrumentistName'],
        ];
    }

    /** @return array<string, mixed> */
    private static function change(array $action): array
    {
        return ['before' => self::line($action, $action['before']), 'after' => self::line($action, $action['after']), 'type' => $action['type'], 'missionId' => $action['missionId']];
    }

    /**
     * @param array<int, array<string, mixed>> $recaps
     * @return array<int, array<string, mixed>>
     */
    private static function sorted(array $recaps): array
    {
        $byStart = static fn (array $x, array $y) => ($x['startAt'] ?? $x['after']['startAt']) <=> ($y['startAt'] ?? $y['after']['startAt']);
        foreach ($recaps as &$r) {
            foreach (['removed', 'added', 'changed', 'withdrawn', 'corrections'] as $k) {
                usort($r[$k], $byStart);
            }
            sort($r['groups']);
            $r['missionIds'] = array_values(array_unique($r['missionIds']));
        }
        unset($r);
        ksort($recaps);

        return $recaps;
    }

    private static function name(User $user): string
    {
        return trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? '')) ?: 'utilisateur ' . $user->getId();
    }

    private static function slug(User $user): string
    {
        // Some iconv builds transliterate "é" as "'e": drop the marks before building the slug.
        $ascii = str_replace(["'", '`', '^', '"', '~'], '', (string) iconv('UTF-8', 'ASCII//TRANSLIT', self::name($user)));

        return trim(strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $ascii !== '' ? $ascii : (string) $user->getId())), '-');
    }
}
