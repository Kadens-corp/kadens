<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Tous les badges du catalogue, comme si on venait de les gagner (#145), pour
 * la page de test `/_dev/badges`.
 *
 * Lu **sur disque** et jamais en base : un dessin ou un nom modifié se voit au
 * rechargement, sans import, et rien n'est gagné. Les secrets y sont en clair,
 * d'où un service qui n'existe pas en prod.
 *
 * @phpstan-import-type Celebration from BadgeCelebrations
 */
#[When('dev')]
#[When('test')]
final class BadgePreview
{
    /** Une valeur de titre plausible, dans l'unité brute de sa mesure. */
    private const TITLE_VALUES = ['kg' => 140.0, 'reps' => 32.0, 's' => 4325.0, 'exos' => 14.0, 'séances' => 22.0, 'km' => 21100.0, 'm D+' => 1250.0];

    public function __construct(
        private readonly BadgeCatalogue $catalogue,
        private readonly BadgeArtwork $artwork,
        private readonly BadgeLabels $labels,
        private readonly BadgeClock $clock,
    ) {
    }

    /** @return list<Celebration> */
    public function all(): array
    {
        $items = [];

        foreach ($this->catalogue->definitions() as $definition) {
            $badge = BadgeCatalogue::fill(
                new Badge($definition['key'], $definition['family'], $definition['rule'], $definition['name'], $definition['description']),
                $definition,
            );

            foreach ($this->levels($badge) as $level) {
                $items[] = $this->celebration($badge, $level);
            }
        }

        return $items;
    }

    /** @return list<int> */
    private function levels(Badge $badge): array
    {
        return match (true) {
            $badge->isTiered() => range(1, max(1, \count($badge->getTiers() ?? []))),
            // Un et deux chiffres : le nombre d'années est écrit dans le dessin.
            BadgeRule::ANNIVERSARY === $badge->getRule() => [1, 10],
            default => [1],
        };
    }

    /** @return Celebration */
    private function celebration(Badge $badge, int $level): array
    {
        $isTitle = !$badge->getFamily()->isPersonal();
        $hasNext = $badge->isTiered() && null !== $badge->thresholdOf($level + 1);

        return [
            'kind' => $isTitle ? 'reign' : 'award',
            'id' => 0,
            'badge' => $badge,
            'svg' => $this->artwork->svg($badge, $level, $badge->getName(), $isTitle ? null : $this->clock->now()),
            'name' => $badge->getName(),
            'family' => $badge->getFamily()->value,
            'level' => $isTitle
                ? $this->labels->titleValue($badge, self::TITLE_VALUES[$badge->getUnit() ?? ''] ?? 10.0)
                : $this->labels->level($badge, $level),
            'description' => $badge->getDescription(),
            'secret' => $badge->isSecret(),
            'league' => $isTitle ? 'Ligue de test' : null,
            'next' => $hasNext ? [
                'label' => $this->labels->level($badge, $level + 1),
                'from' => $this->labels->threshold($badge, $level),
                'progress' => 0.4,
            ] : null,
            'before' => $this->artwork->before($badge, $level),
            'beaten' => $isTitle ? $this->labels->titleValue($badge, 0.9 * (self::TITLE_VALUES[$badge->getUnit() ?? ''] ?? 10.0)) : null,
        ];
    }
}
