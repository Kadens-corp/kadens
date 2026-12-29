<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Un jour en français court, comme on le dit : « Hier · jeu. 19 nov. ».
 * Écrit une fois pour le flux d'amis et la fiche athlète du coach.
 */
final class DayLabel
{
    private const DAYS = ['lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.', 'dim.'];
    private const MONTHS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];

    /** « jeu. 19 nov. » */
    public static function short(\DateTimeImmutable $date): string
    {
        return sprintf(
            '%s %d %s',
            self::DAYS[(int) $date->format('N') - 1],
            (int) $date->format('j'),
            self::MONTHS[(int) $date->format('n') - 1],
        );
    }

    /** « Aujourd'hui · ven. 20 nov. », « Hier · jeu. 19 nov. », « mer. 18 nov. ». */
    public static function full(\DateTimeImmutable $date, \DateTimeImmutable $today): string
    {
        $short = self::short($date);

        return match ($date->format('Y-m-d')) {
            $today->format('Y-m-d') => 'Aujourd\'hui · '.$short,
            $today->modify('-1 day')->format('Y-m-d') => 'Hier · '.$short,
            default => $short,
        };
    }

    /** « Aujourd'hui », « Hier », « Il y a 5 j », puis la date au-delà d'un mois. */
    public static function since(\DateTimeImmutable $date, \DateTimeImmutable $today): string
    {
        $days = (int) $date->setTime(0, 0)->diff($today->setTime(0, 0))->format('%r%a');

        return match (true) {
            $days <= 0 => 'Aujourd\'hui',
            1 === $days => 'Hier',
            $days <= 31 => sprintf('Il y a %d j', $days),
            default => $date->format('d/m/Y'),
        };
    }
}
