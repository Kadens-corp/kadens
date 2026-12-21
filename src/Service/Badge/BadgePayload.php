<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\BadgeAward;
use App\Entity\TitleReign;
use App\Entity\User;
use App\Repository\TitleReignRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Les badges tout juste gagnés, tels que les reçoit l'app mobile (#145) dans
 * la réponse du `PUT /api/schedule/{uuid}`, pour jouer l'animation de
 * déblocage. Le mobile ne recalcule aucune règle : il montre ce que le serveur
 * a décidé.
 *
 * Le dessin part **en ligne** (`svg`) : l'app n'a ni à le télécharger ni à
 * savoir où il vit. Un secret n'y figure qu'une fois débloqué, et c'est ce qui
 * permet d'écrire `secret` : il ne dit plus rien de ce qui reste à trouver.
 *
 * Remis au mobile = célébré : l'écran web ne le rejouera pas.
 */
final class BadgePayload
{
    public function __construct(
        private readonly BadgeArtwork $artwork,
        private readonly BadgeLabels $labels,
        private readonly BadgeEngine $engine,
        private readonly BadgeFactsLoader $loader,
        private readonly BadgeClock $clock,
        private readonly TitleReignRepository $reigns,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param list<BadgeAward> $awards
     * @param list<TitleReign> $reigns
     *
     * @return list<array<string, mixed>>
     */
    public function unlocked(User $user, array $awards, array $reigns): array
    {
        $awards = array_values(array_filter($awards, static fn (BadgeAward $a): bool => $a->getUser()->getId() === $user->getId()));
        $reigns = array_values(array_filter($reigns, static fn (TitleReign $r): bool => $r->getHolder()->getId() === $user->getId()));

        if ([] === $awards && [] === $reigns) {
            return [];
        }

        // Un palier qui saute deux niveaux d'un coup ne se fête qu'au plus haut.
        $highest = [];
        foreach ($awards as $award) {
            $key = $award->getBadge()->getBadgeKey();
            if (!isset($highest[$key]) || $award->getLevel() > $highest[$key]->getLevel()) {
                $highest[$key] = $award;
            }
        }

        $facts = $this->loader->load($user);
        $now = $this->clock->now();
        $items = [];

        foreach ($highest as $award) {
            $badge = $award->getBadge();
            $level = $award->getLevel();
            $next = $badge->isTiered() ? $badge->thresholdOf($level + 1) : null;
            $progress = null === $next || null === $facts ? null : $this->engine->progress($badge, $facts);

            $items[] = [
                'key' => $badge->getBadgeKey(),
                'family' => $badge->getFamily()->value,
                'name' => $badge->getName(),
                'description' => $badge->getDescription(),
                'level' => $level,
                'levelLabel' => $this->labels->level($badge, $level),
                'secret' => $badge->isSecret(),
                'awardedAt' => $award->getAwardedAt()->format(\DATE_ATOM),
                'svg' => $this->artwork->raw($badge, $level, $award->getAwardedAt()),
                'next' => null === $next ? null : [
                    'level' => $level + 1,
                    'label' => $this->labels->level($badge, $level + 1),
                    'progress' => null === $progress ? null : round(min(1, $progress / $next), 3),
                ],
                'before' => $this->artwork->before($badge, $level),
                'beaten' => null,
            ];
        }

        foreach ($reigns as $reign) {
            $badge = $reign->getBadge();
            $beaten = $this->reigns->beatenBy($reign);
            $items[] = [
                'key' => $badge->getBadgeKey(),
                'family' => $badge->getFamily()->value,
                'name' => $badge->getName(),
                'description' => $badge->getDescription(),
                'level' => 1,
                'levelLabel' => $this->labels->titleValue($badge, $reign->getValue()),
                'league' => $reign->getLeague()->getName(),
                'secret' => false,
                'awardedAt' => $reign->getSince()->format(\DATE_ATOM),
                'svg' => $this->artwork->raw($badge),
                'next' => null,
                'before' => null,
                'beaten' => null === $beaten ? null : $this->labels->titleValue($badge, $beaten->getValue()),
            ];
            $reign->setCelebratedAt($now);
        }

        foreach ($awards as $award) {
            $award->setCelebratedAt($now);
        }
        $this->em->flush();

        return $items;
    }
}
