<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Une valeur qui ne se cumule pas, gagnée à la première fois qu'elle atteint
 * le seuil (#145). Paramètre `measure` :
 *
 * - `week_streak` : semaines ISO d'affilée avec au moins une séance ;
 * - `relative_strength` (`refKeys`) : meilleure charge sur ces exos, divisée
 *   par le poids de corps du profil (rien sans poids renseigné) ;
 * - `sum_of_bests` (`groups`) : somme des meilleures charges de chaque groupe
 *   d'exercices (squat + couché + soulevé de terre), une fois chacun réalisé.
 */
final class PeakRule implements RuleEvaluator, ProgressRule
{
    public function rule(): BadgeRule
    {
        return BadgeRule::PEAK;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        return Thresholds::reach($badge, $this->points($badge, $facts));
    }

    /** Le meilleur atteint : une série de semaines cassée garde son record. */
    public function progress(Badge $badge, BadgeFacts $facts): float
    {
        $values = array_map(static fn (array $p): float => $p['value'], $this->points($badge, $facts));

        return [] === $values ? 0.0 : max($values);
    }

    /** @return list<array{at: \DateTimeImmutable, value: float, proof: list<string>}> */
    private function points(Badge $badge, BadgeFacts $facts): array
    {
        $params = new Params($badge->getParams());

        return match ($params->string('measure')) {
            'week_streak' => $this->weekStreak($facts),
            'relative_strength' => $this->relativeStrength($facts, $params->strings('refKeys')),
            'sum_of_bests' => $this->sumOfBests($facts, $params->groups('groups')),
            default => [],
        };
    }

    /** @return list<array{at: \DateTimeImmutable, value: float, proof: list<string>}> */
    private function weekStreak(BadgeFacts $facts): array
    {
        $points = [];
        $streak = 0;
        $lastMonday = null;

        foreach ($facts->sessions as $session) {
            $monday = $session->at->modify('monday this week')->setTime(0, 0);

            if (null !== $lastMonday && $monday == $lastMonday) {
                continue;
            }

            $streak = null !== $lastMonday && $monday == $lastMonday->modify('+7 days') ? $streak + 1 : 1;
            $lastMonday = $monday;
            $points[] = ['at' => $session->at, 'value' => (float) $streak, 'proof' => [$session->proof()]];
        }

        return $points;
    }

    /**
     * @param list<string> $refKeys
     *
     * @return list<array{at: \DateTimeImmutable, value: float, proof: list<string>}>
     */
    private function relativeStrength(BadgeFacts $facts, array $refKeys): array
    {
        $bodyweight = $facts->user->getWeightKg();

        if (null === $bodyweight || $bodyweight <= 0) {
            return [];
        }

        $points = [];
        foreach ($facts->sessions as $session) {
            $best = 0.0;
            foreach ($session->sets as $set) {
                if ($set->isLoaded() && $set->isOneOf($refKeys)) {
                    $best = max($best, (float) $set->weightKg);
                }
            }
            if ($best > 0) {
                $points[] = ['at' => $session->at, 'value' => $best / $bodyweight, 'proof' => [$session->proof()]];
            }
        }

        return $points;
    }

    /**
     * @param list<list<string>> $groups
     *
     * @return list<array{at: \DateTimeImmutable, value: float, proof: list<string>}>
     */
    private function sumOfBests(BadgeFacts $facts, array $groups): array
    {
        if ([] === $groups) {
            return [];
        }

        $bests = array_fill(0, \count($groups), 0.0);
        $proofs = [];
        $points = [];

        foreach ($facts->sessions as $session) {
            $changed = false;
            foreach ($session->sets as $set) {
                if (!$set->isLoaded()) {
                    continue;
                }
                foreach ($groups as $index => $refKeys) {
                    if ($set->isOneOf($refKeys) && (float) $set->weightKg > $bests[$index]) {
                        $bests[$index] = (float) $set->weightKg;
                        $proofs[$index] = $session->proof();
                        $changed = true;
                    }
                }
            }

            if ($changed && !\in_array(0.0, $bests, true)) {
                $points[] = ['at' => $session->at, 'value' => array_sum($bests), 'proof' => array_values(array_unique($proofs))];
            }
        }

        return $points;
    }
}
