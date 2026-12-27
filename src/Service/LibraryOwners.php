<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\CoachingRepository;

/**
 * Les propriétaires dont les exercices perso sont visibles d'une application :
 * soi, ses athlètes acceptés et ses coachs acceptés. La bibliothèque globale
 * s'ajoute dans le repository.
 *
 * **La portée est symétrique, et c'est voulu** : c'est celle de
 * `ExerciseVoter::VIEW`, la seule règle à double sens du projet (`CLAUDE.md`
 * §3). Elle existe parce que le compositeur croise les deux bibliothèques : une
 * séance composée par le coach peut poser ses propres variantes maison dans le
 * programme de l'athlète. Descendre moins que ça afficherait des exercices sans
 * fiche. Ce n'est pas la portée des index web (`CoachedLibrary`), qui est
 * dirigée : ici on parle de ce qu'on peut **lire**, pas de ce qu'on retrouve dans
 * sa bibliothèque.
 */
final class LibraryOwners
{
    public function __construct(
        private readonly CoachingRepository $coachings,
    ) {
    }

    /**
     * @return list<User>
     */
    public function for(User $user): array
    {
        $owners = [$user];

        foreach ($this->coachings->findAcceptedAthletes($user) as $coaching) {
            $athlete = $coaching->getAthlete();
            if (null !== $athlete) {
                $owners[] = $athlete;
            }
        }

        foreach ($this->coachings->findAcceptedCoaches($user) as $coaching) {
            $coach = $coaching->getCoach();
            if (null !== $coach) {
                $owners[] = $coach;
            }
        }

        return $owners;
    }
}
