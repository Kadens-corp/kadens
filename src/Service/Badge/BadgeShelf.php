<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\Badge;
use App\Entity\BadgeAward;
use App\Entity\League;
use App\Entity\TitleReign;
use App\Entity\User;
use App\Enum\BadgeFamily;
use App\Enum\BadgeMetal;
use App\Repository\BadgeAwardRepository;
use App\Repository\BadgeRepository;
use App\Repository\LeagueMembershipRepository;
use App\Repository\TitleReignRepository;

/**
 * La vitrine des badges d'une personne, sur son profil (#145) : les titres de
 * ses ligues (le sien, ceux à battre avec leur détenteur, les anciens), ses
 * badges gagnés au plus haut niveau, et un cachet de cire par secret à trouver.
 *
 * **Un secret ne quitte jamais le serveur avant déblocage** : ni son nom, ni
 * son dessin, ni une classe `hidden`. Seul leur nombre se devine, par les
 * cachets, qui sont tous le même dessin générique.
 *
 * @phpstan-type Earned array{badge: Badge, level: int, svg: string|null, label: string|null, date: \DateTimeImmutable}
 * @phpstan-type TitleRow array{badge: Badge, svg: string|null, state: 'mine'|'beat'|'vacant', holder: User|null, value: string|null, since: \DateTimeImmutable|null}
 * @phpstan-type Former array{badge: Badge, svg: string|null, value: string, since: \DateTimeImmutable, until: \DateTimeImmutable}
 * @phpstan-type LeagueShelf array{league: League, active: bool, titles: list<TitleRow>, former: list<Former>}
 */
final class BadgeShelf
{
    public function __construct(
        private readonly BadgeRepository $badges,
        private readonly BadgeAwardRepository $awards,
        private readonly LeagueMembershipRepository $memberships,
        private readonly TitleReignRepository $reigns,
        private readonly BadgeArtwork $artwork,
        private readonly BadgeLabels $labels,
        private readonly BadgeClock $clock,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->clock->isEnabled();
    }

    /**
     * @return array{earned: list<Earned>, leagues: list<LeagueShelf>, titlesHeld: int, secretsLeft: int, seals: list<string>}
     */
    public function for(User $user): array
    {
        $earned = $this->earned($user);
        $leagues = $this->leagues($user);

        $found = [];
        foreach ($earned as $item) {
            $found[$item['badge']->getBadgeKey()] = true;
        }
        $secretsLeft = \count(array_filter(
            $this->badges->findBy(['secret' => true, 'active' => true]),
            static fn (Badge $b): bool => !isset($found[$b->getBadgeKey()]),
        ));

        $titlesHeld = 0;
        foreach ($leagues as $league) {
            foreach ($league['titles'] as $title) {
                $titlesHeld += 'mine' === $title['state'] ? 1 : 0;
            }
        }

        return [
            'earned' => $earned,
            'leagues' => $leagues,
            'titlesHeld' => $titlesHeld,
            'secretsLeft' => $secretsLeft,
            'seals' => array_values(array_filter(array_map(fn (): ?string => $this->artwork->seal(), range(1, max(1, $secretsLeft))))),
        ];
    }

    /**
     * Chaque badge à son plus haut niveau non révoqué, les paliers d'abord,
     * puis le reste du plus récent au plus ancien.
     *
     * @return list<Earned>
     */
    private function earned(User $user): array
    {
        /** @var array<string, BadgeAward> $top */
        $top = [];
        foreach ($this->awards->findBy(['user' => $user, 'revokedAt' => null]) as $award) {
            $key = $award->getBadge()->getBadgeKey();
            if (!isset($top[$key]) || $award->getLevel() > $top[$key]->getLevel()) {
                $top[$key] = $award;
            }
        }

        $items = array_values($top);
        usort($items, static function (BadgeAward $a, BadgeAward $b): int {
            $tier = [$b->getBadge()->isTiered(), $b->getAwardedAt()] <=> [$a->getBadge()->isTiered(), $a->getAwardedAt()];

            return 0 !== $tier ? $tier : $a->getBadge()->getPosition() <=> $b->getBadge()->getPosition();
        });

        return array_map(fn (BadgeAward $a): array => [
            'badge' => $a->getBadge(),
            'level' => $a->getLevel(),
            'svg' => $this->artwork->svg($a->getBadge(), $a->getLevel(), null, $a->getAwardedAt()),
            'label' => $a->getBadge()->isTiered() ? BadgeMetal::ofLevel($a->getLevel())?->getLabel() : $this->labels->level($a->getBadge(), $a->getLevel()),
            'date' => $this->clock->local($a->getAwardedAt()),
        ], $items);
    }

    /** @return list<LeagueShelf> */
    private function leagues(User $user): array
    {
        $titles = $this->badges->findBy(['family' => BadgeFamily::TITLE, 'active' => true], ['position' => 'ASC']);
        $shelves = [];

        foreach ($this->memberships->findBy(['user' => $user, 'leftAt' => null]) as $membership) {
            $league = $membership->getLeague();
            $current = [];
            foreach ($this->reigns->findBy(['league' => $league, 'until' => null]) as $reign) {
                $current[$reign->getBadge()->getBadgeKey()] = $reign;
            }

            $rows = [];
            foreach ($titles as $title) {
                $reign = $current[$title->getBadgeKey()] ?? null;
                $mine = null !== $reign && $reign->getHolder()->getId() === $user->getId();
                $rows[] = [
                    'badge' => $title,
                    'svg' => $this->artwork->svg($title),
                    'state' => null === $reign ? 'vacant' : ($mine ? 'mine' : 'beat'),
                    'holder' => $reign?->getHolder(),
                    'value' => null === $reign ? null : $this->labels->titleValue($title, $reign->getValue()),
                    'since' => null === $reign ? null : $this->clock->local($reign->getSince()),
                ];
            }
            usort($rows, static fn (array $a, array $b): int => ('mine' === $b['state']) <=> ('mine' === $a['state']));

            $former = array_map(fn (TitleReign $r): array => [
                'badge' => $r->getBadge(),
                'svg' => $this->artwork->svg($r->getBadge()),
                'value' => $this->labels->titleValue($r->getBadge(), $r->getValue()),
                'since' => $this->clock->local($r->getSince()),
                'until' => $this->clock->local($r->getUntil() ?? $r->getSince()),
            ], array_values(array_filter(
                $this->reigns->findBy(['league' => $league, 'holder' => $user], ['since' => 'DESC']),
                static fn (TitleReign $r): bool => !$r->isCurrent(),
            )));

            $shelves[] = [
                'league' => $league,
                'active' => $league->titlesAreActive(),
                'titles' => $rows,
                'former' => $former,
            ];
        }

        return $shelves;
    }
}
