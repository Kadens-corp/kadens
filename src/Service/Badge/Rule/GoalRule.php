<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/** Un objectif clos comme atteint, d'échéance postérieure au lancement (#145). */
final class GoalRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::GOAL;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $first = $facts->achievedGoals[0] ?? null;

        return Thresholds::once(null === $first ? null : ['at' => $first['at'], 'proof' => [$first['proof']]]);
    }
}
