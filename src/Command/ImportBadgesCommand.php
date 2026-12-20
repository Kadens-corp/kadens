<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Badge;
use App\Repository\BadgeRepository;
use App\Service\Badge\BadgeCatalogue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Synchronise la table `badge` avec les catalogues sur disque (#145) :
 * `data/badges/catalogue.json` (publics, dans le dépôt) et
 * `var/badges/catalogue.json` (secrets, déposés à la main en prod).
 *
 * Même logique que `app:import-exercises` : on apparie sur la clé, on converge
 * (une ligne trouvée est réécrite, pas sautée), et la clé ne change plus une
 * fois posée, elle porte les attributions. Créer un badge = ajouter une entrée
 * et son dessin, puis relancer la commande : aucun déploiement.
 *
 * Un badge en base absent des fichiers n'est pas supprimé (ses attributions
 * comptent) : il est signalé. Pour le retirer du jeu, `"active": false`.
 */
#[AsCommand(name: 'app:badges:import', description: 'Synchronise le catalogue des badges (data/badges et var/badges)')]
final class ImportBadgesCommand extends Command
{
    public function __construct(
        private readonly BadgeCatalogue $catalogue,
        private readonly BadgeRepository $badges,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $definitions = $this->catalogue->definitions();
        } catch (\InvalidArgumentException|\JsonException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $existing = [];
        foreach ($this->badges->findAll() as $badge) {
            $existing[$badge->getBadgeKey()] = $badge;
        }

        $created = $updated = 0;
        $missingArt = [];

        foreach ($definitions as $definition) {
            $badge = $existing[$definition['key']] ?? null;

            if (null === $badge) {
                $badge = new Badge($definition['key'], $definition['family'], $definition['rule'], $definition['name'], $definition['description']);
                $this->em->persist($badge);
                ++$created;
            } else {
                ++$updated;
            }

            unset($existing[$definition['key']]);

            $badge
                ->setFamily($definition['family'])
                ->setRule($definition['rule'])
                ->setName($definition['name'])
                ->setDescription($definition['description'])
                ->setParams($definition['params'])
                ->setTiers($definition['tiers'])
                ->setUnit($definition['unit'])
                ->setUnitScale($definition['unitScale'])
                ->setSecret($definition['secret'])
                ->setActive($definition['active'])
                ->setPosition($definition['position']);

            $levels = $badge->isTiered() ? range(1, \count($badge->getTiers() ?? [])) : [1];
            foreach ($levels as $level) {
                if (null === $this->catalogue->artPath($badge, $level)) {
                    $missingArt[] = $badge->isTiered() ? $definition['key'].'-'.$level : $definition['key'];
                }
            }
        }

        $this->em->flush();

        $io->success(sprintf('%d badge(s) créé(s), %d mis à jour.', $created, $updated));

        if ([] !== $missingArt) {
            $io->warning('Dessin manquant : '.implode(', ', $missingArt));
        }

        if ([] !== $existing) {
            $io->note('En base mais absents des catalogues (laissés tels quels) : '.implode(', ', array_keys($existing)));
        }

        return Command::SUCCESS;
    }
}
