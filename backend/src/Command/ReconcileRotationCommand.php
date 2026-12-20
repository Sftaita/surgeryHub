<?php

namespace App\Command;

use App\Entity\PlanningDeployment;
use App\Entity\User;
use App\Enum\PlanningDeploymentStatus;
use App\Notification\RotationCorrectionNotifier;
use App\Service\RotationReconciliationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * D-197 (BL-123) — reconciles the published missions of the "one week out of two" posts placed
 * on the wrong week by the D-195 ISO parity. Without --apply: dry run, nothing is written.
 *
 *   1. app:planning:reconcile-rotation --site=1 --from=2027-01-01 --to=2027-01-31
 *        dry run: every correction (before → after), its checks, the ambiguities, the plan hash.
 *   2. app:planning:reconcile-rotation --site=1 --from=… --to=… --apply --expect-hash=<hash> --actor=<managerId>
 *        one transaction; refused if the plan changed or a correction is blocked; NO notification;
 *        writes a JSON journal (var/reconciliation by default).
 *   3. app:planning:reconcile-rotation --journal=<file> --replaces-deployment=<id> [--exclude-user=<id>…] --preview-emails=<dir>
 *        renders the message of every person concerned (HTML + PDF) to files — nothing is sent.
 *   4. app:planning:reconcile-rotation --journal=<file> --replaces-deployment=<id> [--exclude-user=<id>…] --send-emails
 *        refused unless every correction is in place; one message per person (corrections, corrected
 *        PDF of the replaced deployment, withdrawn pool offer, manager summary) — idempotent: a second
 *        run sends nothing; writes a send report next to the journal.
 *   R. app:planning:reconcile-rotation --journal=<file> --revert --actor=<managerId>
 *
 * Exit codes: 0 = done / nothing pending; 1 = corrections pending (dry run), refused or failed;
 * 2 = invalid options.
 */
#[AsCommand(
    name: 'app:planning:reconcile-rotation',
    description: 'Corrige les missions publiées des rotations « une semaine sur deux » inversées par la parité ISO (D-197) — simulation seule sans --apply.',
)]
final class ReconcileRotationCommand extends Command
{
    public function __construct(
        private readonly RotationReconciliationService $service,
        private readonly RotationCorrectionNotifier $notifier,
        private readonly EntityManagerInterface $em,
        #[Autowire('%kernel.project_dir%/var/reconciliation')]
        private readonly string $journalDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('site', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Site (id, répétable). Obligatoire pour la simulation et --apply.');
        $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'Début de la fenêtre (YYYY-MM-DD).');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED, 'Fin de la fenêtre (YYYY-MM-DD).');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Applique les corrections (exige --expect-hash et --actor).');
        $this->addOption('expect-hash', null, InputOption::VALUE_REQUIRED, 'Hash du plan validé (affiché par la simulation).');
        $this->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Id du manager qui a validé la correction (tracé dans l\'audit).');
        $this->addOption('journal', null, InputOption::VALUE_REQUIRED, 'Journal JSON d\'un --apply (pour --preview-emails, --send-emails, --revert).');
        $this->addOption('journal-dir', null, InputOption::VALUE_REQUIRED, 'Dossier où écrire le journal (défaut : var/reconciliation).');
        $this->addOption('preview-emails', null, InputOption::VALUE_REQUIRED, 'Rend les récapitulatifs en HTML dans ce dossier, sans rien envoyer.');
        $this->addOption('send-emails', null, InputOption::VALUE_NONE, 'Envoie un récapitulatif par personne concernée (idempotent).');
        $this->addOption('revert', null, InputOption::VALUE_NONE, 'Rétablit l\'état antérieur des missions du journal.');
        $this->addOption('json', null, InputOption::VALUE_REQUIRED, 'Écrit aussi le plan de la simulation dans ce fichier JSON.');
        $this->addOption('replaces-deployment', null, InputOption::VALUE_REQUIRED, 'Déploiement dont les PDF sont remplacés (ses destinataires reçoivent leur PDF corrigé).');
        $this->addOption('exclude-user', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Utilisateur à ne pas informer (id, répétable) — décision explicite, listée au manager.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $journalFile = $input->getOption('journal');
        $modes = array_filter([
            'apply'   => (bool) $input->getOption('apply'),
            'preview' => $input->getOption('preview-emails') !== null,
            'send'    => (bool) $input->getOption('send-emails'),
            'revert'  => (bool) $input->getOption('revert'),
        ]);
        if (count($modes) > 1) {
            $io->error('Une seule action à la fois : --apply, --preview-emails, --send-emails ou --revert.');

            return Command::INVALID;
        }
        $mode = array_key_first($modes) ?? 'dry-run';

        if (in_array($mode, ['preview', 'send', 'revert'], true)) {
            $journal = is_string($journalFile) && is_file($journalFile) ? json_decode((string) file_get_contents($journalFile), true) : null;
            if (!is_array($journal) || ($journal['kind'] ?? null) !== 'D-197/reconcile-rotation') {
                $io->error('--journal=<fichier> d\'un --apply est requis (illisible ou d\'un autre type).');

                return Command::INVALID;
            }

            if ($mode === 'revert') {
                return $this->revert($io, $journal, $input->getOption('actor'));
            }
            [$replaced, $excluded, $error] = $this->audienceOptions($input, $journal);
            if ($error !== null) {
                $io->error($error);

                return Command::INVALID;
            }

            return $mode === 'preview'
                ? $this->preview($io, $journal, (string) $input->getOption('preview-emails'), $replaced, $excluded)
                : $this->send($io, $journal, (string) $journalFile, $replaced, $excluded);
        }

        $siteIds = [];
        foreach ((array) $input->getOption('site') as $id) {
            if (!ctype_digit((string) $id)) {
                $io->error(sprintf('--site attend un identifiant entier, reçu « %s ».', $id));

                return Command::INVALID;
            }
            $siteIds[] = (int) $id;
        }
        $from = $this->date($input->getOption('from'));
        $to   = $this->date($input->getOption('to'));
        if ($siteIds === [] || $from === null || $to === null || $to < $from) {
            $io->error('--site, --from et --to (YYYY-MM-DD, --to ≥ --from) sont requis.');

            return Command::INVALID;
        }

        if ($mode === 'apply') {
            $hash  = (string) $input->getOption('expect-hash');
            $actor = $this->actor($input->getOption('actor'));
            if ($hash === '' || $actor === null) {
                $io->error('--apply exige --expect-hash=<hash du plan validé> et --actor=<id d\'un manager ou admin actif>.');

                return Command::INVALID;
            }
            $io->title('Correction des rotations (D-197) — écriture');
            try {
                $journal = $this->service->apply($siteIds, $from, $to, $hash, $actor);
            } catch (\Throwable $e) {
                $io->error('Rien n\'a été écrit : ' . $e->getMessage());

                return Command::FAILURE;
            }
            $dir = (string) ($input->getOption('journal-dir') ?? $this->journalDir);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $file = sprintf('%s/reconcile-rotation-%s-%s.json', rtrim($dir, '/'), $journal['planHash'], (new \DateTimeImmutable())->format('Ymd-His'));
            file_put_contents($file, json_encode($journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->table($io, $journal['actions']);
            $io->success(sprintf('%d mission(s) corrigée(s), aucune notification envoyée. Journal : %s', count($journal['actions']), $file));
            $io->note(sprintf("Étapes suivantes : --journal=%s --preview-emails=<dossier>, puis --send-emails après validation.\nRetour arrière : --journal=%s --revert --actor=<id>.", $file, $file));

            return Command::SUCCESS;
        }

        $plan = $this->service->plan($siteIds, $from, $to);
        if ($input->getOption('json') !== null) {
            file_put_contents((string) $input->getOption('json'), json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $io->title(sprintf('Correction des rotations (D-197) — simulation, aucune écriture (sites %s, %s → %s)', implode(',', $siteIds), $plan['window']['from'], $plan['window']['to']));
        if ($plan['actions'] === [] && $plan['ambiguities'] === []) {
            $io->success('Aucune mission hors règle : rien à corriger.');

            return Command::SUCCESS;
        }
        $this->table($io, $plan['actions']);
        foreach ($plan['actions'] as $a) {
            foreach ($a['blocking'] as $b) {
                $io->text(sprintf('<error>BLOQUANT</error> #%d : %s', $a['missionId'], $b));
            }
            foreach ($a['notes'] as $n) {
                $io->text(sprintf('<comment>À savoir</comment> #%d : %s', $a['missionId'], $n));
            }
        }
        if ($plan['ambiguities'] !== []) {
            $io->warning("Situations ambiguës, à arbitrer par un manager (jamais corrigées automatiquement) :\n- " . implode("\n- ", array_map(
                static fn (array $x) => sprintf('#%d (%s, Dr %s, %s) : %s', $x['missionId'], $x['status'], $x['surgeonName'], $x['before']['occurrenceDate'], $x['reason']),
                $plan['ambiguities'],
            )));
        }
        $recaps = $this->notifier->recaps(['actions' => $plan['actions']]);
        $io->text(sprintf('Personnes qui recevront un récapitulatif après application : %d (%s).', count($recaps), implode(', ', array_map(static fn (array $r) => '#' . $r['userId'], $recaps))));
        if ($input->getOption('replaces-deployment') !== null || $input->getOption('exclude-user') !== []) {
            [$replaced, $excluded, $error] = $this->audienceOptions($input, $plan);
            if ($error !== null) {
                $io->error($error);

                return Command::INVALID;
            }
            $this->audience($io, $plan, $replaced, $excluded);
        }
        $io->note(sprintf('Hash du plan : %s — appliquer : --apply --expect-hash=%s --actor=<id>.', $plan['hash'], $plan['hash']));

        return Command::FAILURE;
    }

    /**
     * @param int[] $excluded
     */
    private function preview(SymfonyStyle $io, array $journal, string $dir, ?PlanningDeployment $replaced, array $excluded): int
    {
        $files = $this->notifier->preview($journal, $dir, $replaced, $excluded);
        $this->audience($io, $journal, $replaced, $excluded);
        $io->success(sprintf("%d fichier(s) écrit(s) dans %s (courriels HTML, PDF, index.txt), aucun envoi.", count($files), $dir));

        return Command::SUCCESS;
    }

    /**
     * @param int[] $excluded
     */
    private function send(SymfonyStyle $io, array $journal, string $journalFile, ?PlanningDeployment $replaced, array $excluded): int
    {
        $io->title('Communication de la correction (D-197, BL-124) — envoi');
        try {
            $outcome = $this->notifier->send($journal, $replaced, $excluded);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        foreach ($outcome as $userId => $result) {
            $io->text(sprintf('#%d [%s] : %s', $userId, $result['groups'], $result['outcome']));
        }
        $report = sprintf('%s.send-%s.json', preg_replace('/\.json$/', '', $journalFile), (new \DateTimeImmutable())->format('Ymd-His'));
        file_put_contents($report, json_encode([
            'kind' => 'D-197/reconcile-rotation/send', 'planHash' => $journal['planHash'], 'sentAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'replacedDeploymentId' => $replaced?->getId(), 'excludedUserIds' => $excluded, 'outcome' => $outcome,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $io->note('Rapport d\'envoi : ' . $report);
        $failed = array_filter($outcome, static fn (array $r) => !str_starts_with($r['outcome'], 'dispatch #'));

        return $failed === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return array{0: ?PlanningDeployment, 1: int[], 2: ?string}
     */
    private function audienceOptions(InputInterface $input, array $journal): array
    {
        $excluded = [];
        foreach ((array) $input->getOption('exclude-user') as $id) {
            if (!ctype_digit((string) $id)) {
                return [null, [], sprintf('--exclude-user attend un identifiant entier, reçu « %s ».', $id)];
            }
            $excluded[] = (int) $id;
        }
        $id = $input->getOption('replaces-deployment');
        if ($id === null) {
            return [null, $excluded, null];
        }
        $deployment = ctype_digit((string) $id) ? $this->em->find(PlanningDeployment::class, (int) $id) : null;
        if ($deployment === null || $deployment->getStatus() !== PlanningDeploymentStatus::DONE) {
            return [null, [], sprintf('--replaces-deployment=%s : déploiement introuvable ou non terminé.', $id)];
        }
        $window = $journal['window'] ?? [];
        if (!in_array($deployment->getSite()?->getId(), $journal['siteIds'] ?? [], true)
            || $deployment->getPeriodFrom()->format('Y-m-d') > ($window['from'] ?? '') || $deployment->getPeriodTo()->format('Y-m-d') < ($window['to'] ?? '')) {
            return [null, [], sprintf('--replaces-deployment=%s : son site ou sa période ne couvre pas la fenêtre corrigée.', $id)];
        }

        return [$deployment, $excluded, null];
    }

    /** @param int[] $excluded */
    private function audience(SymfonyStyle $io, array $journal, ?PlanningDeployment $replaced, array $excluded): void
    {
        $plan = $this->notifier->plan($journal, $replaced, $excluded);
        $rows = [];
        foreach ($plan['recipients'] + $plan['excluded'] as $r) {
            $rows[] = ['#' . $r['userId'], $r['role'], implode('+', $r['groups']), count($r['removed']), count($r['added']), count($r['changed']) + count($r['corrections']), count($r['withdrawn']),
                isset($plan['excluded'][$r['userId']]) ? 'EXCLU' : 'oui'];
        }
        $io->table(['personne', 'rôle', 'groupes', 'retirées', 'ajoutées', 'corrigées', 'plus dispo.', 'envoi'], $rows);
        $io->text(sprintf('%d message(s), un par personne ; %d exclu(s).', count($plan['recipients']), count($plan['excluded'])));
    }

    private function revert(SymfonyStyle $io, array $journal, mixed $actorId): int
    {
        $actor = $this->actor($actorId);
        if ($actor === null) {
            $io->error('--revert exige --actor=<id d\'un manager ou admin actif>.');

            return Command::INVALID;
        }
        try {
            $ids = $this->service->revert($journal, $actor);
        } catch (\Throwable $e) {
            $io->error('Rien n\'a été écrit : ' . $e->getMessage());

            return Command::FAILURE;
        }
        $io->success(sprintf('%d mission(s) rétablie(s) dans leur état antérieur, aucune notification : #%s', count($ids), implode(', #', $ids)));

        return Command::SUCCESS;
    }

    /** @param list<array<string, mixed>> $actions */
    private function table(SymfonyStyle $io, array $actions): void
    {
        $slot = static fn (array $s) => sprintf('%s %s–%s', substr((string) $s['startAt'], 0, 10), substr((string) $s['startAt'], 11, 5), substr((string) $s['endAt'], 11, 5));
        $io->table(
            ['mission', 'action', 'statut', 'chirurgien', 'avant', 'poste avant', 'instr. avant', 'après', 'poste après', 'instr. après', 'contrôles'],
            array_map(static fn (array $a) => [
                $a['missionId'], $a['type'], $a['status'], $a['surgeonName'],
                $slot($a['before']), $a['before']['postId'], $a['before']['instrumentistName'] ?? '—',
                $slot($a['after']), $a['after']['postId'], $a['after']['instrumentistName'] ?? '—',
                $a['blocking'] === [] ? 'OK' : 'BLOQUÉ',
            ], $actions),
        );
    }

    private function actor(mixed $id): ?User
    {
        if (!is_string($id) || !ctype_digit($id)) {
            return null;
        }
        $user = $this->em->find(User::class, (int) $id);
        if ($user === null || !$user->isActive() || array_intersect($user->getRoles(), ['ROLE_MANAGER', 'ROLE_ADMIN']) === []) {
            return null;
        }

        return $user;
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);

        return $d === false ? null : $d;
    }
}
