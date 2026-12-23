<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

/**
 * Les jours qui ne s'écrivent pas « MM-JJ » (#145) : Pâques, vendredi 13,
 * premier mercredi de juin, pleine lune, anniversaire, heure palindrome.
 * Tous se calculent, aucun n'appelle de service tiers.
 */
final class SpecialDays
{
    /** Durée moyenne d'une lunaison, en jours. */
    private const float SYNODIC_MONTH = 29.530588853;

    /** Une nouvelle lune de référence : 6 janvier 2000, 18 h 14 UTC. */
    private const int NEW_MOON_REFERENCE = 947182440;

    public static function matches(string $day, \DateTimeImmutable $local, ?\DateTimeImmutable $birthDate = null): bool
    {
        return match ($day) {
            'easter' => self::isEaster($local),
            'friday_13' => '5' === $local->format('N') && '13' === $local->format('d'),
            'first_wednesday_june' => '06' === $local->format('m') && '3' === $local->format('N') && (int) $local->format('j') <= 7,
            'full_moon' => self::isFullMoonNight($local),
            'birthday' => null !== $birthDate && $birthDate->format('m-d') === $local->format('m-d'),
            default => false,
        };
    }

    /** Le dimanche de Pâques (calendrier grégorien, algorithme de Meeus). */
    public static function isEaster(\DateTimeImmutable $local): bool
    {
        $year = (int) $local->format('Y');
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $dayOfMonth = (($h + $l - 7 * $m + 114) % 31) + 1;

        return sprintf('%02d-%02d', $month, $dayOfMonth) === $local->format('m-d');
    }

    /**
     * Une nuit de pleine lune : l'âge de la lune, à minuit le soir du jour donné,
     * tombe à moins d'un jour de la pleine lune. Précision de quelques heures,
     * largement assez pour juger une soirée.
     */
    public static function isFullMoonNight(\DateTimeImmutable $local): bool
    {
        $midnight = $local->setTime(23, 59, 59);
        $days = ($midnight->getTimestamp() - self::NEW_MOON_REFERENCE) / 86400;
        $age = fmod($days, self::SYNODIC_MONTH);
        $age = $age < 0 ? $age + self::SYNODIC_MONTH : $age;

        return abs($age - self::SYNODIC_MONTH / 2) < 1.0;
    }

    /** 12:21, 20:02, 11:11 : « HHMM » se lit dans les deux sens. */
    public static function isPalindromeTime(\DateTimeImmutable $local): bool
    {
        $digits = $local->format('Hi');

        return $digits === strrev($digits);
    }
}
