<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Service\Badge\Achievement;

/**
 * Le passage des seuils d'un palier (#145). Une mesure se donne comme une suite
 * chronologique de points (moment, valeur courante, preuve) ; chaque niveau est
 * gagné au premier point qui atteint son seuil, avec sa propre date. Avoir le
 * niveau 3 implique les niveaux 1 et 2, qui gardent la leur.
 */
final class Thresholds
{
    private const float EPSILON = 1e-6;

    /**
     * @param list<array{at: \DateTimeImmutable, value: float, proof: list<string>}> $points
     *
     * @return list<Achievement>
     */
    public static function reach(Badge $badge, array $points): array
    {
        $achievements = [];
        $level = 1;
        $threshold = $badge->thresholdOf($level);

        foreach ($points as $point) {
            while (null !== $threshold && $point['value'] + self::EPSILON >= $threshold) {
                $achievements[] = new Achievement($level, $point['at'], $point['proof']);
                $threshold = $badge->thresholdOf(++$level);
            }

            if (null === $threshold) {
                break;
            }
        }

        return $achievements;
    }

    /**
     * Un badge sans niveau : gagné au premier fait qui le mérite.
     *
     * @param array{at: \DateTimeImmutable, proof: list<string>}|null $first
     *
     * @return list<Achievement>
     */
    public static function once(?array $first): array
    {
        return null === $first ? [] : [new Achievement(1, $first['at'], $first['proof'])];
    }
}
