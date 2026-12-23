<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\BadgeAward;
use App\Entity\TitleReign;
use App\Entity\User;
use App\Repository\BadgeAwardRepository;
use App\Repository\TitleReignRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * La file des déblocages à fêter sur le web (#145) : ce qui a été gagné et
 * jamais montré, ni ici ni sur le téléphone (`celebratedAt` null). L'écran de
 * déblocage la lit sur la page où l'on arrive, puis la vide.
 *
 * @phpstan-type Celebration array{kind: 'award'|'reign', id: int, badge: \App\Entity\Badge, svg: string|null, name: string, family: string, level: string|null, description: string, secret: bool, league: string|null, next: array{label: string|null, from: string|null, progress: float}|null, before: array{kind: 'upgrade'|'seal', svg: string}|null, beaten: string|null}
 */
final class BadgeCelebrations
{
    public function __construct(
        private readonly BadgeAwardRepository $awards,
        private readonly TitleReignRepository $reigns,
        private readonly BadgeArtwork $artwork,
        private readonly BadgeLabels $labels,
        private readonly BadgeEngine $engine,
        private readonly BadgeFactsLoader $loader,
        private readonly BadgeClock $clock,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<Celebration> */
    public function pending(?User $user): array
    {
        if (null === $user || !$this->clock->isEnabled()) {
            return [];
        }

        $awards = $this->awards->findBy(['user' => $user, 'celebratedAt' => null, 'revokedAt' => null], ['awardedAt' => 'ASC']);
        $reigns = $this->reigns->findBy(['holder' => $user, 'celebratedAt' => null, 'until' => null], ['since' => 'ASC']);

        if ([] === $awards && [] === $reigns) {
            return [];
        }

        // Un palier qui saute deux niveaux d'un coup ne se fête qu'au plus haut.
        $top = [];
        foreach ($awards as $award) {
            $key = $award->getBadge()->getBadgeKey();
            if (!isset($top[$key]) || $award->getLevel() > $top[$key]->getLevel()) {
                $top[$key] = $award;
            }
        }

        $facts = null;
        $items = [];
        foreach ($top as $award) {
            $badge = $award->getBadge();
            $level = $award->getLevel();
            $nextThreshold = $badge->isTiered() ? $badge->thresholdOf($level + 1) : null;
            $next = null;
            if (null !== $nextThreshold) {
                $facts ??= $this->loader->load($user);
                $progress = null === $facts ? 0.0 : (float) $this->engine->progress($badge, $facts);
                $next = [
                    'label' => $this->labels->level($badge, $level + 1),
                    'from' => $this->labels->threshold($badge, $level),
                    'progress' => max(0.0, min(1.0, $progress / $nextThreshold)),
                ];
            }

            $items[] = [
                'kind' => 'award',
                'id' => (int) $award->getId(),
                'badge' => $badge,
                'svg' => $this->artwork->svg($badge, $level, $badge->getName(), $award->getAwardedAt()),
                'name' => $badge->getName(),
                'family' => $badge->getFamily()->value,
                'level' => $this->labels->level($badge, $level),
                'description' => $badge->getDescription(),
                'secret' => $badge->isSecret(),
                'league' => null,
                'next' => $next,
                'before' => $this->artwork->before($badge, $level),
                'beaten' => null,
            ];
        }

        foreach ($reigns as $reign) {
            $badge = $reign->getBadge();
            $beaten = $this->reigns->beatenBy($reign);
            $items[] = [
                'kind' => 'reign',
                'id' => (int) $reign->getId(),
                'badge' => $badge,
                'svg' => $this->artwork->svg($badge, 1, $badge->getName()),
                'name' => $badge->getName(),
                'family' => $badge->getFamily()->value,
                'level' => $this->labels->titleValue($badge, $reign->getValue()),
                'description' => $badge->getDescription(),
                'secret' => false,
                'league' => $reign->getLeague()->getName(),
                'next' => null,
                'before' => null,
                'beaten' => null === $beaten ? null : $this->labels->titleValue($badge, $beaten->getValue()),
            ];
        }

        return $items;
    }

    /**
     * Montré : ne revient plus. Seules les lignes du compte sont touchées, un
     * identifiant d'un autre est ignoré.
     *
     * @param list<int> $awardIds
     * @param list<int> $reignIds
     */
    public function markCelebrated(User $user, array $awardIds, array $reignIds): void
    {
        $now = $this->clock->now();

        // Tous les niveaux du badge partent avec le plus haut, qui seul a été montré.
        $keys = [];
        foreach ([] === $awardIds ? [] : $this->awards->findBy(['id' => $awardIds, 'user' => $user]) as $award) {
            $keys[] = $award->getBadge();
        }
        foreach ([] === $keys ? [] : $this->awards->findBy(['user' => $user, 'badge' => $keys, 'celebratedAt' => null]) as $award) {
            $award->setCelebratedAt($now);
        }

        foreach ([] === $reignIds ? [] : $this->reigns->findBy(['id' => $reignIds, 'holder' => $user]) as $reign) {
            $reign->setCelebratedAt($now);
        }

        $this->em->flush();
    }
}
