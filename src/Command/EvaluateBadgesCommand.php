<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserRepository;
use App\Service\Badge\BadgeRefresh;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Recalcule les badges (#145), d'un compte ou de tous, puis les titres des
 * ligues. C'est ce que fait le cron quotidien (`/cron/badges`), à la main.
 */
#[AsCommand(name: 'app:badges:evaluate', description: 'Recalcule les badges et les titres (un compte ou tous)')]
final class EvaluateBadgesCommand extends Command
{
    public function __construct(
        private readonly BadgeRefresh $refresh,
        private readonly UserRepository $users,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('user', null, InputOption::VALUE_REQUIRED, 'Email du compte à recalculer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = $input->getOption('user');

        if (\is_string($email)) {
            $user = $this->users->findOneBy(['email' => $email]);
            if (null === $user) {
                $io->error(sprintf('Aucun compte « %s ».', $email));

                return Command::FAILURE;
            }
            $report = $this->refresh->refresh([$user]);
        } else {
            $report = $this->refresh->all();
        }

        $io->success(sprintf('%d compte(s) recalculé(s), %d badge(s) gagné(s), %d titre(s) changé(s) de main.', $report['users'], $report['awarded'], $report['titles']));

        return Command::SUCCESS;
    }
}
