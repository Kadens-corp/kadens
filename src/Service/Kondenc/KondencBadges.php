<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use App\Entity\User;
use App\Repository\BadgeAwardRepository;
use App\Repository\TitleReignRepository;
use App\Service\Badge\BadgeClock;

/**
 * Les badges d'une personne sur l'année racontée (#142) : ceux gagnés dans
 * l'année, au plus haut niveau atteint cette année-là, et les titres tenus à la
 * fin. Un titre perdu en janvier compte encore : l'année, elle, est finie.
 *
 * L'année se découpe à minuit heure de Paris, comme les badges à date.
 *
 * @phpstan-import-type BadgeFact from KondencFacts
 */
final readonly class KondencBadges
{
    public function __construct(
        private BadgeAwardRepository $awards,
        private TitleReignRepository $reigns,
        private BadgeClock $clock,
    ) {
    }

    /** @return list<BadgeFact> un par badge, sans ordre */
    public function during(User $user, int $year): array
    {
        if (!$this->clock->isEnabled()) {
            return [];
        }

        $from = new \DateTimeImmutable(\sprintf('%d-01-01', $year), $this->clock->zone());
        $until = new \DateTimeImmutable(\sprintf('%d-01-01', $year + 1), $this->clock->zone());

        $facts = [];
        foreach ($this->awards->wonBetween($user, $from, $until) as $award) {
            $key = $award->getBadge()->getBadgeKey();
            if ($award->getLevel() > ($facts[$key]['level'] ?? 0)) {
                $facts[$key] = ['badge' => $award->getBadge(), 'level' => $award->getLevel(), 'wonAt' => $award->getAwardedAt()];
            }
        }
        foreach ($this->reigns->heldAt($user, $until) as $reign) {
            if ($reign->getLeague()->titlesAreActive()) {
                $facts[$reign->getBadge()->getBadgeKey()] = ['badge' => $reign->getBadge(), 'level' => 1, 'wonAt' => $reign->getSince()];
            }
        }

        return array_values($facts);
    }
}
