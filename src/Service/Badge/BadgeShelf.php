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
use App\Service\Badge\Fact\BadgeFacts;

/**
 * La vitrine des badges d'une personne, sur son profil (#145) : les titres de
 * ses ligues (le sien, ceux à battre avec leur détenteur, les anciens), ses
 * badges gagnés au plus haut niveau, et un cachet de cire par secret à trouver.
 *
 * **Un secret ne quitte jamais le serveur avant déblocage** : ni son nom, ni
 * son dessin, ni une classe `hidden`. Seul leur nombre se devine, par les
 * cachets, qui sont tous le même dessin générique.
 *
 * @phpstan-type Level array{label: string, date: \DateTimeImmutable|null}
 * @phpstan-type Progress array{current: string, next: string, ratio: float}
 * @phpstan-type Card array{badge: Badge, earned: bool, level: int, svg: string|null, label: string, levels: list<Level>, date: \DateTimeImmutable|null, progress: Progress|null}
 * @phpstan-type TitleRow array{badge: Badge, svg: string|null, state: 'mine'|'beat'|'vacant', holder: User|null, value: string|null, since: \DateTimeImmutable|null}
 * @phpstan-type Former array{badge: Badge, svg: string|null, value: string, since: \DateTimeImmutable, until: \DateTimeImmutable}
 * @phpstan-type LeagueShelf array{league: League, active: bool, titles: list<TitleRow>, former: list<Former>}
 *
 * Les badges publics pas encore gagnés se montrent aussi, grisés, avec ce
 * qu'il faut faire et, pour un palier, où l'on en est. Chaque carte porte de
 * quoi remplir sa fiche détaillée (niveaux datés, progression).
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
        private readonly BadgeFactsLoader $loader,
        private readonly BadgeEngine $engine,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->clock->isEnabled();
    }

    /**
     * @return array{earned: list<Card>, locked: array<string, list<Card>>, leagues: list<LeagueShelf>, titlesHeld: int, secretsLeft: int, seals: list<string>}
     */
    public function for(User $user): array
    {
        $facts = $this->loader->load($user);
        $earned = $this->earned($user, $facts);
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
            'locked' => $this->locked($found, $facts),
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
     * @return list<Card>
     */
    private function earned(User $user, ?BadgeFacts $facts): array
    {
        /** @var array<string, array{0: BadgeAward, 1: array<int, BadgeAward>}> $byBadge le plus haut niveau, puis tous */
        $byBadge = [];
        foreach ($this->awards->findBy(['user' => $user, 'revokedAt' => null]) as $award) {
            $key = $award->getBadge()->getBadgeKey();
            $top = $byBadge[$key][0] ?? $award;
            $byBadge[$key] = [
                $award->getLevel() > $top->getLevel() ? $award : $top,
                ($byBadge[$key][1] ?? []) + [$award->getLevel() => $award],
            ];
        }

        $tops = array_values($byBadge);

        usort($tops, static function (array $a, array $b): int {
            $order = [$b[0]->getBadge()->isTiered(), $b[0]->getAwardedAt()] <=> [$a[0]->getBadge()->isTiered(), $a[0]->getAwardedAt()];

            return 0 !== $order ? $order : $a[0]->getBadge()->getPosition() <=> $b[0]->getBadge()->getPosition();
        });

        return array_map(function (array $pair) use ($facts): array {
            /** @var BadgeAward $top */
            [$top, $levels] = $pair;
            $badge = $top->getBadge();
            $date = $this->clock->local($top->getAwardedAt());
            $metal = $badge->isTiered() ? BadgeMetal::ofLevel($top->getLevel())?->getLabel() : $this->labels->level($badge, $top->getLevel());

            return [
                'badge' => $badge,
                'earned' => true,
                'level' => $top->getLevel(),
                'svg' => $this->artwork->svg($badge, $top->getLevel(), null, $top->getAwardedAt()),
                'label' => (null === $metal ? '' : $metal.' · ').$date->format('d.m.y'),
                'levels' => $this->levels($badge, $levels),
                'date' => $date,
                'progress' => $this->progress($badge, $top->getLevel(), $facts),
            ];
        }, $tops);
    }

    /**
     * Les badges publics pas encore gagnés, par famille. Jamais un secret : il
     * reste un cachet tant qu'on ne l'a pas trouvé.
     *
     * @param array<string, true> $found
     *
     * @return array<string, list<Card>> par libellé de famille
     */
    private function locked(array $found, ?BadgeFacts $facts): array
    {
        $groups = [];
        foreach ([BadgeFamily::TIER, BadgeFamily::EVENT, BadgeFamily::FEAT] as $family) {
            $cards = [];
            foreach ($this->badges->findBy(['family' => $family, 'active' => true, 'secret' => false], ['position' => 'ASC']) as $badge) {
                if (isset($found[$badge->getBadgeKey()])) {
                    continue;
                }
                $cards[] = [
                    'badge' => $badge,
                    'earned' => false,
                    'level' => 0,
                    'svg' => $this->artwork->svg($badge, 1),
                    'label' => $badge->isTiered() ? (string) $this->labels->threshold($badge, 1) : 'À gagner',
                    'levels' => $this->levels($badge, []),
                    'date' => null,
                    'progress' => $this->progress($badge, 0, $facts),
                ];
            }
            if ([] !== $cards) {
                $groups[self::pluralOf($family)] = $cards;
            }
        }

        return $groups;
    }

    /**
     * Les niveaux d'un palier, chacun avec sa date s'il est gagné ; les années
     * d'un anniversaire gagnées ; rien pour un badge sans niveau.
     *
     * @param array<int, BadgeAward> $won par niveau
     *
     * @return list<Level>
     */
    private function levels(Badge $badge, array $won): array
    {
        ksort($won);
        $levels = [];
        if ($badge->isTiered()) {
            foreach (array_keys($badge->getTiers() ?? []) as $index) {
                $award = $won[$index + 1] ?? null;
                $levels[] = [
                    'label' => (string) $this->labels->level($badge, $index + 1),
                    'date' => null === $award ? null : $this->clock->local($award->getAwardedAt()),
                ];
            }
        } elseif (\count($won) > 1) {
            foreach ($won as $level => $award) {
                $levels[] = ['label' => (string) $this->labels->level($badge, $level), 'date' => $this->clock->local($award->getAwardedAt())];
            }
        }

        return $levels;
    }

    /**
     * Où en est un palier par rapport au niveau suivant, null au dernier niveau
     * ou pour un badge sans seuils.
     *
     * @return Progress|null
     */
    private function progress(Badge $badge, int $level, ?BadgeFacts $facts): ?array
    {
        $next = $badge->isTiered() ? $badge->thresholdOf($level + 1) : null;
        if (null === $next || null === $facts) {
            return null;
        }

        $current = (float) $this->engine->progress($badge, $facts);

        return [
            'current' => $this->labels->amount($badge, $current),
            'next' => (string) $this->labels->level($badge, $level + 1),
            'ratio' => max(0.0, min(1.0, $current / $next)),
        ];
    }

    private static function pluralOf(BadgeFamily $family): string
    {
        return match ($family) {
            BadgeFamily::TIER => 'Paliers',
            BadgeFamily::EVENT => 'Événements',
            BadgeFamily::FEAT => 'Exploits',
            BadgeFamily::TITLE => 'Titres',
        };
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
