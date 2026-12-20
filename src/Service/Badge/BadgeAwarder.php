<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\BadgeAward;
use App\Entity\User;
use App\Repository\BadgeAwardRepository;
use App\Repository\BadgeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Met les badges personnels d'une personne d'accord avec son réalisé (#145).
 *
 * **Le serveur décide, seul, et tout est recalculé.** Chaque évaluation relit
 * le réalisé depuis le lancement et rejoue toutes les règles ; ce qui en sort
 * est la vérité, la table s'y conforme :
 *
 * - mérité et absent : la ligne est créée, à célébrer (`celebratedAt` null) ;
 * - mérité et présent : date et preuve suivent le calcul (une séance plus
 *   ancienne arrivée par une synchro différée avance la date) ;
 * - présent et plus mérité : **révoqué** (`revokedAt`), jamais supprimé. C'est
 *   « un badge reste gagné tant que sa preuve existe » : une séance supprimée
 *   que rien ne remplace fait tomber le badge, ou le niveau d'un palier ;
 * - révoqué et de nouveau mérité : la révocation est levée, sans nouvelle fête.
 *
 * Un badge retiré du jeu (`active` faux) n'est plus évalué : ses attributions
 * restent telles quelles.
 */
final class BadgeAwarder
{
    public function __construct(
        private readonly BadgeFactsLoader $loader,
        private readonly BadgeEngine $engine,
        private readonly BadgeRepository $badges,
        private readonly BadgeAwardRepository $awards,
        private readonly BadgeClock $clock,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return list<BadgeAward> les niveaux gagnés pour la première fois par ce calcul
     *
     * @phpstan-impure lit et écrit la base : deux appels peuvent différer
     */
    public function sync(User $user): array
    {
        $facts = $this->loader->load($user);

        if (null === $facts) {
            return [];
        }

        $badges = array_values(array_filter(
            $this->badges->findBy(['active' => true]),
            static fn ($b): bool => $b->getFamily()->isPersonal(),
        ));
        $achievements = $this->engine->evaluate($badges, $facts);

        $existing = [];
        foreach ($this->awards->findBy(['user' => $user]) as $award) {
            $existing[$award->getBadge()->getBadgeKey()][$award->getLevel()] = $award;
        }

        $now = $this->clock->now();
        $new = [];

        foreach ($badges as $badge) {
            $key = $badge->getBadgeKey();
            $earned = [];
            foreach ($achievements[$key] ?? [] as $achievement) {
                $earned[$achievement->level] = $achievement;
            }

            foreach ($earned as $level => $achievement) {
                $award = $existing[$key][$level] ?? null;
                if (null === $award) {
                    $award = new BadgeAward($user, $badge, $level, $achievement->at, $achievement->proof);
                    $this->em->persist($award);
                    $new[] = $award;

                    continue;
                }

                $award->setAwardedAt($achievement->at)->setProof($achievement->proof);
                if ($award->isRevoked()) {
                    $award->setRevokedAt(null);
                }
            }

            foreach ($existing[$key] ?? [] as $level => $award) {
                if (!isset($earned[$level]) && !$award->isRevoked()) {
                    $award->setRevokedAt($now);
                }
            }
        }

        $this->em->flush();

        return $new;
    }
}
