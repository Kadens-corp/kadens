<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/** Une sortie importée d'un de ces sports (`activities`) d'au moins `minDistanceM` mètres (#145). */
final class ActivityRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::ACTIVITY;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $params = new Params($badge->getParams());
        $types = $params->strings('activities');
        $min = $params->float('minDistanceM') ?? 0;

        foreach ($facts->activities as $activity) {
            if ($activity->isOneOf($types) && ($activity->distanceMeters ?? 0) >= $min) {
                return Thresholds::once(['at' => $activity->moment, 'proof' => [$activity->proof()]]);
            }
        }

        return [];
    }
}
