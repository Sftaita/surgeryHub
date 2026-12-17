<?php

namespace App\Command;

use App\Enum\RecurrenceWeekPattern;
use App\Service\RecurrenceAlternationRestorationService;
use App\Service\RecurrenceWeekPatternClassifier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * D-197 (BL-123) — rewrites the posts stored as an ISO parity by D-195 into their explicit
 * continuous alternation (ALTERNATING, interval 2, anchor 2024-01-01 / 2024-01-08). Replaces
 * `app:recurrence:classify-week-pattern` (D-195, B00-1 cancelled). Without --apply / --revert:
 * check only, nothing is written.
 *
 *   app:recurrence:restore-alternation --from=2027-01-01 --to=2027-03-31
 *   app:recurrence:restore-alternation --apply --post=10 --post=11 …   (writes a JSON journal)
 *   app:recurrence:restore-alternation --revert=<journal.json>
 *
 * --apply requires explicit --post ids (no "all" mode). Idempotent: a second --apply skips the
 * posts already explicit. Exit codes: 0 = nothing pending / change written; 1 = posts to restore
 * remain (check mode) or a named post was skipped; 2 = invalid options.
 */
#[AsCommand(
    name: 'app:recurrence:restore-alternation',
    description: 'Rétablit l\'alternance continue des postes « une semaine sur deux » classés ISO par D-195 (D-197) — vérification seule sans --apply.',
)]
final class RestoreRecurrenceAlternationCommand extends Command
{
    public function __construct(
        private readonly RecurrenceAlternationRestorationService $service,
        #[Autowire('%kernel.project_dir%/var/reconciliation')]
        private readonly string $journalDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'Début de la fenêtre de contrôle (YYYY-MM-DD), défaut : aujourd\'hui.');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED, 'Fin de la fenêtre (YYYY-MM-DD), défaut : +13 semaines.');
        $this->addOption('post', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Poste (id, répétable). Obligatoire avec --apply.');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Réécrit les postes nommés en alternance continue explicite (une transaction, journal JSON).');
        $this->addOption('revert', null, InputOption::VALUE_REQUIRED, 'Rétablit l\'état antérieur depuis le journal JSON d\'un --apply.');
        $this->addOption('journal-dir', null, InputOption::VALUE_REQUIRED, 'Dossier du journal JSON (défaut : var/reconciliation).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply  = (bool) $input->getOption('apply');
        $revert = $input->getOption('revert');
        if ($apply && $revert !== null) {
            $io->error('--apply et --revert sont exclusifs.');

            return Command::INVALID;
        }

        if ($revert !== null) {
            $journal = is_file((string) $revert) ? json_decode((string) file_get_contents((string) $revert), true) : null;
            if (!is_array($journal) || ($journal['kind'] ?? null) !== 'D-197/restore-alternation' || !is_array($journal['previous'] ?? null)) {
                $io->error('Journal illisible ou d\'un autre type.');

                return Command::INVALID;
            }
            $io->title('Retour arrière de la restauration D-197 — écriture');
            $result = $this->service->revert($journal['previous']);
            $io->listing(array_map(static fn (int $id) => sprintf('poste #%d : état antérieur rétabli', $id), $result['applied']) ?: ['aucun changement']);
            foreach ($result['skipped'] as $id => $reason) {
                $io->warning(sprintf('poste #%d ignoré : %s', $id, $reason));
            }

            return $result['skipped'] === [] ? Command::SUCCESS : Command::FAILURE;
        }

        $postIds = [];
        foreach ((array) $input->getOption('post') as $id) {
            if (!ctype_digit((string) $id)) {
                $io->error(sprintf('--post attend un identifiant entier, reçu « %s ».', $id));

                return Command::INVALID;
            }
            $postIds[] = (int) $id;
        }
        if ($apply && $postIds === []) {
            $io->error('--apply exige au moins un --post=<id> explicite.');

            return Command::INVALID;
        }

        if ($apply) {
            $io->title('Restauration de l\'alternance continue (D-197) — écriture');
            $result = $this->service->restore($postIds);
            foreach ($result['applied'] as $id => $before) {
                $anchor = RecurrenceWeekPatternClassifier::continuousAnchor(RecurrenceWeekPattern::tryFrom((string) $before['weekPattern']))?->format('Y-m-d') ?? $before['anchorDate'];
                $io->text(sprintf('poste #%d : %s / %d / %s → ALTERNATING / 2 / %s (alternance continue)', $id, $before['weekPattern'] ?? 'NULL', $before['interval'], $before['anchorDate'], $anchor));
            }
            if ($result['applied'] === []) {
                $io->text('aucun changement');
            } else {
                $dir = (string) ($input->getOption('journal-dir') ?? $this->journalDir);
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                $file = sprintf('%s/restore-alternation-%s.json', rtrim($dir, '/'), (new \DateTimeImmutable())->format('Ymd-His'));
                file_put_contents($file, json_encode([
                    'kind' => 'D-197/restore-alternation',
                    'at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                    'previous' => $result['applied'],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $io->success(sprintf('Journal : %s (retour arrière : --revert=%s)', $file, $file));
            }
            foreach ($result['skipped'] as $id => $reason) {
                $io->warning(sprintf('poste #%d ignoré : %s', $id, $reason));
            }

            return $result['skipped'] === [] ? Command::SUCCESS : Command::FAILURE;
        }

        foreach (['from', 'to'] as $opt) {
            if ($input->getOption($opt) !== null && $this->date($input->getOption($opt)) === null) {
                $io->error(sprintf('--%s attend une date YYYY-MM-DD.', $opt));

                return Command::INVALID;
            }
        }
        $from = $this->date($input->getOption('from')) ?? new \DateTimeImmutable('today');
        $to   = $this->date($input->getOption('to')) ?? $from->modify('+13 weeks');
        if ($to < $from) {
            $io->error('--to doit être postérieur ou égal à --from.');

            return Command::INVALID;
        }

        $io->title(sprintf('Alternance continue (D-197) — vérification, aucune écriture (%s → %s)', $from->format('Y-m-d'), $to->format('Y-m-d')));
        $plan = $this->service->plan($from, $to, $postIds === [] ? null : $postIds);
        if ($plan === []) {
            $io->success('Aucun poste une semaine sur deux.');

            return Command::SUCCESS;
        }
        $fmt = static fn (?array $r) => $r === null ? '—' : sprintf('%s/%d/%s', $r['weekPattern'] ?? 'NULL', $r['interval'], $r['anchorDate']);
        $io->table(
            ['poste', 'actif', 'chirurgien', 'instr.', 'site', 'période', 'jours', 'stocké', 'cible', 'état', 'brouillons'],
            array_map(static fn (array $r) => [
                $r['postId'], $r['active'] ? 'oui' : 'non', $r['surgeonId'] ?? '—', $r['instrumentistId'] ?? '—', $r['siteId'] ?? '—', $r['period'],
                implode(',', $r['weekdays']), $fmt($r['stored']), $fmt($r['target']), $r['status'], implode(',', $r['draftVersionIds']) ?: '—',
            ], $plan),
        );
        foreach ($plan as $r) {
            $io->text(sprintf('Poste #%d — occurrences (règle corrigée) : %s', $r['postId'], implode(' ', $r['occurrences']) ?: '—'));
            if ($r['misaligned'] !== []) {
                $io->warning(sprintf("Poste #%d — lié à des dates hors règle corrigée (app:planning:reconcile-rotation) :\n- %s", $r['postId'], implode("\n- ", $r['misaligned'])));
            }
        }

        $pending = count(array_filter($plan, static fn (array $r) => $r['status'] === RecurrenceAlternationRestorationService::TO_RESTORE));
        $io->note(sprintf('%d poste(s) à restaurer. Écrire : --apply --post=<id> (un ou plusieurs).', $pending));

        return $pending === 0 ? Command::SUCCESS : Command::FAILURE;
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
