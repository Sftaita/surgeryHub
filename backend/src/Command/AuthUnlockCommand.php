<?php

namespace App\Command;

use App\Security\Throttle\AuthThrottle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** D-199 — support: lifts the account-wide wait caused by a distributed attack. */
#[AsCommand(name: 'app:auth:unlock', description: 'D-199 — lève l\'attente de connexion d\'un compte (attaque distribuée).')]
final class AuthUnlockCommand extends Command
{
    public function __construct(private readonly AuthThrottle $throttle)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $done = $this->throttle->unlock((string) $input->getArgument('email'));
        (new SymfonyStyle($input, $output))->success($done ? 'Attente levée.' : 'Aucune attente en cours pour ce compte.');

        return Command::SUCCESS;
    }
}
