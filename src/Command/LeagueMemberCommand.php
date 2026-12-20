<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\LeagueMembership;
use App\Repository\LeagueMembershipRepository;
use App\Repository\LeagueRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Fait entrer un compte dans une ligue, ou l'en fait sortir (#145).
 *
 * La v1 n'a qu'une ligue, « Kadens Bêta », et pas d'écran pour la gérer : les
 * testeurs y entrent par la console, comme les comptes se créent. Sortir pose
 * `leftAt` (les titres changent de main au calcul suivant, avec la trace
 * « Ancien »), revenir rouvre la même ligne.
 */
#[AsCommand(name: 'app:league:member', description: 'Ajoute un compte à une ligue, ou l\'en retire avec --leave')]
final class LeagueMemberCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly LeagueRepository $leagues,
        private readonly LeagueMembershipRepository $memberships,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'Email du compte')
            ->addOption('league', null, InputOption::VALUE_REQUIRED, 'Slug de la ligue', 'kadens-beta')
            ->addOption('leave', null, InputOption::VALUE_NONE, 'Retire le compte de la ligue');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        /** @var string $email */
        $email = $input->getArgument('email');
        /** @var string $slug */
        $slug = $input->getOption('league');

        $user = $this->users->findOneBy(['email' => $email]);
        $league = $this->leagues->findOneBy(['slug' => $slug]);

        if (null === $user || null === $league) {
            $io->error(null === $user ? sprintf('Aucun compte « %s ».', $email) : sprintf('Aucune ligue « %s ».', $slug));

            return Command::FAILURE;
        }

        $membership = $this->memberships->findOneBy(['league' => $league, 'user' => $user]);

        if ($input->getOption('leave')) {
            if (null === $membership || !$membership->isActive()) {
                $io->note('Ce compte n\'est pas dans la ligue.');

                return Command::SUCCESS;
            }

            $membership->setLeftAt(new \DateTimeImmutable());
            $this->em->flush();
            $io->success(sprintf('%s a quitté %s.', $user->getDisplayName(), $league->getName()));

            return Command::SUCCESS;
        }

        if (null === $membership) {
            $this->em->persist(new LeagueMembership($league, $user));
        } elseif (!$membership->isActive()) {
            $membership->setLeftAt(null)->setJoinedAt(new \DateTimeImmutable());
        } else {
            $io->note('Ce compte est déjà dans la ligue.');

            return Command::SUCCESS;
        }

        $this->em->flush();
        $io->success(sprintf('%s a rejoint %s.', $user->getDisplayName(), $league->getName()));

        return Command::SUCCESS;
    }
}
