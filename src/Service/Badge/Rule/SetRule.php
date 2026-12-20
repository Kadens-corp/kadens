<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Une série de travail sur ces exercices (`refKeys`) qui passe un seuil
 * (#145) : `minReps`, `minWeightKg`, ou `minBodyweightRatio` (la charge rapportée
 * au poids du profil, rien sans poids renseigné). Les seuils se cumulent.
 */
final class SetRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::SET;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $params = new Params($badge->getParams());
        $refKeys = $params->strings('refKeys');
        $minReps = $params->int('minReps');
        $minWeight = $params->float('minWeightKg');
        $ratio = $params->float('minBodyweightRatio');
        $bodyweight = $facts->user->getWeightKg();

        if (null !== $ratio) {
            if (null === $bodyweight || $bodyweight <= 0) {
                return [];
            }
            $minWeight = max($minWeight ?? 0, $ratio * $bodyweight);
        }

        foreach ($facts->sessions as $session) {
            foreach ($session->sets as $set) {
                if (!$set->isOneOf($refKeys)) {
                    continue;
                }
                if (null !== $minReps && ($set->reps ?? 0) < $minReps) {
                    continue;
                }
                if (null !== $minWeight && (!$set->isLoaded() || (float) $set->weightKg < $minWeight)) {
                    continue;
                }

                return Thresholds::once(['at' => $session->at, 'proof' => [$session->proof()]]);
            }
        }

        return [];
    }
}
