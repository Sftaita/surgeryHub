<?php

namespace App\Command;

use App\Repository\FreeSchedulePostRepository;
use App\Service\FreeSchedulePostService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * D-194 (D-9) — daily extension of the rolling horizon (FreeSchedulePostService::HORIZON_WEEKS) of
 * every ACTIVE free post: the occurrences entering the horizon are created in « Salles
 * disponibles ». Idempotent and never destructive (FreeSchedulePostService::synchronize()): a
 * second run creates nothing; a reserved date is never touched. Each post in its own transaction.
 *
 * The production cron line is enabled separately, on explicit authorisation (D-9). Without it, the
 * horizon is still extended at every creation / modification / reactivation of a post.
 *
 * --dry-run: what would be created, nothing written.
 */
#[AsCommand(
    name: 'app:free-posts:materialize',
    description: 'D-194 — étend l\'horizon des postes libres actifs dans « Salles disponibles » (idempotent, jamais destructif). --dry-run pour prévisualiser.',
)]
class MaterializeFreePostsCommand extends Command
{
    public function __construct(
        private readonly FreeSchedulePostRepository $posts,
        private readonly FreeSchedulePostService $service,
        private readonly \App\Service\FreePostPreassignmentService $preassignments,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Prévisualise sans rien écrire.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $rows = [];
        $created = 0;

        foreach ($this->posts->findActive() as $post) {
            $impact = $dryRun ? $this->service->materializationPreview($post) : $this->service->materialize($post);
            $created += $impact['created'];
            if ($impact['created'] > 0 || $impact['withdrawn'] > 0 || $impact['restored'] > 0) {
                $rows[] = [$post->getId(), $post->getTitle(), $post->getSite()?->getName() ?? '—', $impact['created'], $impact['withdrawn'], $impact['restored']];
            }
        }

        // D-194 (lot 04) — answers never given, engagements nobody reserved by their release day.
        $expired = $this->preassignments->expireDue(dryRun: $dryRun);

        if ($rows !== []) {
            $io->table(['Poste', 'Titre', 'Site', 'Créées', 'Retirées', 'Rendues'], $rows);
        }
        $io->success(sprintf('%s%d occurrence(s) créée(s) jusqu\'au %s.', $dryRun ? '[dry-run] ' : '', $created, FreeSchedulePostService::horizonEnd()->format('d/m/Y')));

        $io->writeln(sprintf('%s%d préaffectation(s) arrivée(s) à échéance.', $dryRun ? '[dry-run] ' : '', $expired));

        return Command::SUCCESS;
    }
}
