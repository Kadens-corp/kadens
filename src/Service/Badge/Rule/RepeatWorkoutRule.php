<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * `times` séances qualifiantes d'affilée faites à partir de la même séance
 * (#145). « La même » = la même racine de lignée (`Workout.origin`) : une
 * copie de plan renommée reste la même séance. Une séance libre casse la série.
 */
final class RepeatWorkoutRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::REPEAT_WORKOUT;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $times = (new Params($badge->getParams()))->int('times') ?? 0;

        if ($times < 2) {
            return [];
        }

        $root = null;
        $streak = [];
        foreach ($facts->sessions as $session) {
            if (null === $session->workoutRootId || $session->workoutRootId !== $root) {
                $root = $session->workoutRootId;
                $streak = [];
            }
            if (null === $root) {
                continue;
            }
            $streak[] = $session->proof();

            if (\count($streak) >= $times) {
                return Thresholds::once(['at' => $session->at, 'proof' => $streak]);
            }
        }

        return [];
    }
}
