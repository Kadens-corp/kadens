<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Le métal d'un niveau de palier (#145). Un palier a quatre niveaux, chacun
 * change de métal et gagne un ornement : bronze nu, argent perlé, or avec
 * lauriers, légende sur fond noir.
 */
enum BadgeMetal: int
{
    case BRONZE = 1;
    case SILVER = 2;
    case GOLD = 3;
    case LEGEND = 4;

    public function getLabel(): string
    {
        return match ($this) {
            self::BRONZE => 'Bronze',
            self::SILVER => 'Argent',
            self::GOLD => 'Or',
            self::LEGEND => 'Légende',
        };
    }

    public static function ofLevel(int $level): ?self
    {
        return self::tryFrom($level);
    }
}
