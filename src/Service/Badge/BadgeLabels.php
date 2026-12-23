<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\Badge;
use App\Enum\BadgeMetal;
use App\Enum\BadgeRule;
use App\Service\UnitFormatter;

/**
 * Les libellés d'un badge (#145), écrits ici et nulle part ailleurs : le
 * profil, l'écran de déblocage et l'API mobile disent la même chose.
 */
final class BadgeLabels
{
    public function __construct(private readonly UnitFormatter $units)
    {
    }

    /** « Or · 100 séances », « 2 ans », ou null pour un badge sans niveau. */
    public function level(Badge $badge, int $level): ?string
    {
        if (BadgeRule::ANNIVERSARY === $badge->getRule()) {
            return $level.' '.($level > 1 ? 'ans' : 'an');
        }

        if (!$badge->isTiered()) {
            return null;
        }

        $metal = BadgeMetal::ofLevel($level)?->getLabel() ?? 'Niveau '.$level;
        $threshold = $this->threshold($badge, $level);

        return null === $threshold ? $metal : $metal.' · '.$threshold;
    }

    /** Le seuil d'un niveau, dans l'unité du badge : « 100 séances », « 25 t », « 1,5 × poids de corps ». */
    public function threshold(Badge $badge, int $level): ?string
    {
        $raw = $badge->thresholdOf($level);

        return null === $raw ? null : $this->amount($badge, $raw);
    }

    /** Une valeur dans l'unité du badge (seuil, progression). */
    public function amount(Badge $badge, float $raw): string
    {
        $value = $raw / $badge->getUnitScale();
        $number = number_format($value, $value < 10 ? 2 : ($value < 100 ? 1 : 0), ',', ' ');
        // Les zéros ne se rognent qu'après la virgule : 100 reste 100, 1,50 devient 1,5.
        if (str_contains($number, ',')) {
            $number = rtrim(rtrim($number, '0'), ',');
        }
        $unit = $badge->getUnit();

        return null === $unit ? $number : $number.' '.$unit;
    }

    /** La valeur d'un titre : « 140 kg », « 32 reps », « 2:05 », « 21,1 km ». */
    public function titleValue(Badge $badge, float $value): string
    {
        return match ($badge->getUnit()) {
            'kg' => $this->units->weight($value),
            's' => $this->units->duration((int) round($value)),
            'km' => $this->units->distance((int) round($value)),
            default => $this->amount($badge, $value),
        };
    }
}
