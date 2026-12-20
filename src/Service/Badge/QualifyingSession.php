<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\ScheduledWorkout;
use App\Enum\ScheduledStatus;

/**
 * **La** définition de la séance qualifiante (#145), écrite ici et nulle part
 * ailleurs. Elle sert à tous les badges : paliers de séances, séries de
 * semaines, Double, Plan tenu, événements, titres.
 *
 * Une séance faite compte si elle remplit au moins une condition :
 * - suivie en direct au moins 20 min (`startedAt` / `endedAt`) ;
 * - ou au moins 5 séries de travail logguées (`LoggedSet::countsAsWorking()`),
 *   pour une séance remplie après coup ;
 * - ou une sortie importée rattachée d'au moins 20 min de temps en mouvement.
 *
 * Le KondenC, lui, compte toute séance faite : c'est le récap de ce qu'on a
 * déclaré, pas un jeu.
 */
final class QualifyingSession
{
    public const int MIN_LIVE_SECONDS = 20 * 60;
    public const int MIN_WORKING_SETS = 5;
    public const int MIN_ACTIVITY_SECONDS = 20 * 60;

    /**
     * @param list<int|null> $attachedMovingSeconds temps en mouvement des sorties rattachées
     */
    public static function qualifies(ScheduledWorkout $session, array $attachedMovingSeconds = []): bool
    {
        if (ScheduledStatus::DONE !== $session->getStatus()) {
            return false;
        }

        $started = $session->getStartedAt();
        $ended = $session->getEndedAt();
        if (null !== $started && null !== $ended && $ended->getTimestamp() - $started->getTimestamp() >= self::MIN_LIVE_SECONDS) {
            return true;
        }

        $working = 0;
        foreach ($session->getLoggedExercises() as $exercise) {
            if ($exercise->isSkipped()) {
                continue;
            }
            foreach ($exercise->getLoggedSets() as $set) {
                if ($set->countsAsWorking() && ++$working >= self::MIN_WORKING_SETS) {
                    return true;
                }
            }
        }

        foreach ($attachedMovingSeconds as $seconds) {
            if (($seconds ?? 0) >= self::MIN_ACTIVITY_SECONDS) {
                return true;
            }
        }

        return false;
    }
}
