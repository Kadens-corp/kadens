<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

/**
 * Une plage horaire « HH:MM » à « HH:MM », bornes de début incluse et de fin
 * exclue, lue en heure de Paris. Sans début : depuis minuit ; sans fin :
 * jusqu'à minuit. Une plage qui passe minuit (22:00 → 02:00) est acceptée.
 */
final class TimeWindow
{
    public static function contains(\DateTimeImmutable $local, ?string $from, ?string $to): bool
    {
        if (null === $from && null === $to) {
            return true;
        }

        $minute = (int) $local->format('G') * 60 + (int) $local->format('i');
        $start = self::minutes($from) ?? 0;
        $end = self::minutes($to) ?? 24 * 60;

        return $start <= $end
            ? $minute >= $start && $minute < $end
            : $minute >= $start || $minute < $end;
    }

    private static function minutes(?string $time): ?int
    {
        if (null === $time || 1 !== preg_match('/^(\d{1,2}):(\d{2})$/', $time, $m)) {
            return null;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }
}
