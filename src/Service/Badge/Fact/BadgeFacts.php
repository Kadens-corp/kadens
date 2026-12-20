<?php

declare(strict_types=1);

namespace App\Service\Badge\Fact;

use App\Entity\User;

/**
 * Tout ce que les règles de badges savent d'une personne (#145), chargé une
 * fois par évaluation (`BadgeFactsLoader`). Les règles ne lisent jamais la base
 * elles-mêmes : elles sont pures, donc testables sans base et rejouables.
 *
 * Tout est postérieur au lancement, sauf deux repères d'avant qui ne font
 * gagner aucun badge mais en conditionnent : les meilleures valeurs par
 * exercice (un PR doit battre une valeur précédente, celles d'avant comptent)
 * et la dernière séance (« Le retour » a besoin d'une séance avant la pause).
 */
final readonly class BadgeFacts
{
    /**
     * @param list<SessionFact>                                                       $sessions   qualifiantes, dans l'ordre chronologique
     * @param list<ActivityFact>                                                      $activities dans l'ordre chronologique
     * @param array<int, array{load: float, reps: int, hold: int}>                    $priorBests par exercice, avant le lancement
     * @param list<array{at: \DateTimeImmutable, proof: list<string>}>               $heldPlanWeeks semaines de plan tenues
     * @param list<array{at: \DateTimeImmutable, proof: string}>                      $achievedGoals
     * @param list<array{at: \DateTimeImmutable, proof: string}>                      $copiesByFriends
     */
    public function __construct(
        public User $user,
        public \DateTimeImmutable $launch,
        public \DateTimeImmutable $now,
        public array $sessions,
        public array $activities,
        public array $priorBests,
        public ?\DateTimeImmutable $lastSessionBeforeLaunch,
        public array $heldPlanWeeks,
        public array $achievedGoals,
        public array $copiesByFriends,
    ) {
    }
}
