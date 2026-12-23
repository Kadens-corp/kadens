<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\ScheduledWorkout;

/**
 * La durée **active** d'une séance suivie en direct (#145), seule durée que
 * lisent les badges (séance qualifiante, Heures de vol, Increvable) et le KondenC.
 *
 * La durée brute (`endedAt - startedAt`) ne vaut rien seule : une séance
 * oubliée ouverte sur le téléphone et close cinq jours plus tard compterait
 * cent heures. On additionne donc les écarts entre le début et chaque série
 * validée, chacun plafonné (`MAX_GAP`) : une pause longue ne compte que pour
 * sa part plausible, et laisser tourner une séance en fond ne rapporte rien.
 * Sans série datée, la durée brute est plafonnée à `MAX_WITHOUT_SETS`.
 *
 * Une série datée de la seconde même du début n'est pas datée : c'est ce qu'écrit
 * l'import d'un historique, qui n'a que l'heure de la séance. La croire donnerait
 * une séance de zéro minute.
 */
final class LiveDuration
{
    public const int MAX_GAP = 30 * 60;
    public const int MAX_WITHOUT_SETS = 4 * 3600;

    public static function of(ScheduledWorkout $session): ?int
    {
        $started = $session->getStartedAt();
        $ended = $session->getEndedAt();

        if (null === $started || null === $ended || $ended < $started) {
            return null;
        }

        $stamps = [];
        foreach ($session->getLoggedExercises() as $exercise) {
            foreach ($exercise->getLoggedSets() as $set) {
                $done = $set->getCompletedAt();
                if (null !== $done && $done > $started && $done <= $ended) {
                    $stamps[] = $done->getTimestamp();
                }
            }
        }

        if ([] === $stamps) {
            return min($ended->getTimestamp() - $started->getTimestamp(), self::MAX_WITHOUT_SETS);
        }

        sort($stamps);
        $total = 0;
        $previous = $started->getTimestamp();
        foreach ($stamps as $stamp) {
            $total += min($stamp - $previous, self::MAX_GAP);
            $previous = $stamp;
        }

        return $total;
    }
}
