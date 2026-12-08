<?php

namespace App\Command;

use App\Service\RecurrenceWeekPatternMigrationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * D-195 — classifies the posts built with the historical "Semaines paires / impaires" presets as
 * ISO 8601 parity (B00-1). Without --apply / --revert: check only, nothing is written.
 *
 *   app:recurrence:classify-week-pattern                         plan (next 13 weeks by default)
 *   app:recurrence:classify-week-pattern --from=2026-12-01 --to=2027-03-31
 *   app:recurrence:classify-week-pattern --apply --post=12 --post=13
 *   app:recurrence:classify-week-pattern --revert --post=12
 *
 * --apply / --revert require explicit --post ids (no "all" mode). Idempotent: a second --apply
 * skips the posts already classified. Exit codes: 0 = nothing pending or change written;
 * 1 = classifiable posts remain (check mode) or a named post was skipped; 2 = invalid options.
 */
#[AsCommand(
    name: 'app:recurrence:classify-week-pattern',
    description: 'Classe les postes « semaines paires / impaires » historiques en parité ISO (D-195) — vérification seule sans --apply.',
)]
final class ClassifyRecurrenceWeekPatternCommand extends Command
{
    public function __construct(private readonly RecurrenceWeekPatternMigrationService $service)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'Début de la fenêtre de comparaison (YYYY-MM-DD), défaut : aujourd\'hui.');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED, 'Fin de la fenêtre (YYYY-MM-DD), défaut : +13 semaines.');
        $this->addOption('post', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Poste (id, répétable). Obligatoire avec --apply / --revert.');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Classe en ISO les postes nommés (une transaction).');
        $this->addOption('revert', null, InputOption::VALUE_NONE, 'Annule la classification ISO des postes nommés (retour exact à l\'état antérieur).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply  = (bool) $input->getOption('apply');
        $revert = (bool) $input->getOption('revert');
        if ($apply && $revert) {
            $io->error('--apply et --revert sont exclusifs.');

            return Command::INVALID;
        }

        $postIds = [];
        foreach ((array) $input->getOption('post') as $id) {
            if (!ctype_digit((string) $id)) {
                $io->error(sprintf('--post attend un identifiant entier, reçu « %s ».', $id));

                return Command::INVALID;
            }
            $postIds[] = (int) $id;
        }
        if (($apply || $revert) && $postIds === []) {
            $io->error('--apply / --revert exigent au moins un --post=<id> explicite.');

            return Command::INVALID;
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

        if ($apply || $revert) {
            $io->title($apply ? 'Classification ISO (D-195) — écriture' : 'Annulation de la classification ISO (D-195) — écriture');
            $result = $apply ? $this->service->apply($postIds) : $this->service->revert($postIds);
            $io->listing(array_map(static fn (int $id) => sprintf('poste #%d : %s', $id, $apply ? 'classé' : 'rétabli'), $result['applied']) ?: ['aucun changement']);
            foreach ($result['skipped'] as $id => $reason) {
                $io->warning(sprintf('poste #%d ignoré : %s', $id, $reason));
            }

            return $result['skipped'] === [] ? Command::SUCCESS : Command::FAILURE;
        }

        $io->title(sprintf('Classification ISO (D-195) — vérification, aucune écriture (%s → %s)', $from->format('Y-m-d'), $to->format('Y-m-d')));
        $plan = $this->service->plan($from, $to, $postIds === [] ? null : $postIds);
        if ($plan === []) {
            $io->success('Aucun poste une semaine sur deux.');

            return Command::SUCCESS;
        }
        $io->table(
            ['poste', 'actif', 'chirurgien', 'site', 'période', 'jours', 'réf.', 'stocké', 'état', 'proposé', 'brouillons'],
            array_map(static fn (array $r) => [
                $r['postId'], $r['active'] ? 'oui' : 'non', $r['surgeonId'] ?? '—', $r['siteId'] ?? '—', $r['period'],
                implode(',', $r['weekdays']), $r['anchorDate'], $r['weekPattern'] ?? 'NULL', $r['status'],
                $r['proposedPattern'] ?? '—', implode(',', $r['draftVersionIds']) ?: '—',
            ], $plan),
        );
        foreach ($plan as $r) {
            if ($r['datesAdded'] === [] && $r['datesRemoved'] === [] && $r['affected'] === []) {
                continue;
            }
            $io->section(sprintf('Poste #%d', $r['postId']));
            $io->text('Dates ajoutées : ' . (implode(' ', $r['datesAdded']) ?: '—'));
            $io->text('Dates retirées : ' . (implode(' ', $r['datesRemoved']) ?: '—'));
            if ($r['affected'] !== []) {
                $io->warning("Existant sur ces dates (jamais modifié) :\n- " . implode("\n- ", $r['affected']));
            }
        }

        $pending = count(array_filter($plan, static fn (array $r) => $r['status'] === RecurrenceWeekPatternMigrationService::CLASSIFIABLE));
        $io->note(sprintf('%d poste(s) classable(s). Écrire : --apply --post=<id> (un ou plusieurs).', $pending));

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
