<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Des records battus dans une même séance (#145) : `minExercises` exos
 * différents (1 pour le premier record, 3 pour un hat trick), et en option un
 * ressenti exact (`feeling`, de 1 à 5).
 */
final class RecordRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::RECORD;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $params = new Params($badge->getParams());
        $min = max(1, $params->int('minExercises') ?? 1);
        $feeling = $params->int('feeling');
        $records = RecordDetector::bySession($facts);

        foreach ($facts->sessions as $session) {
            if (\count($records[$session->id] ?? []) >= $min && (null === $feeling || $feeling === $session->feeling)) {
                return Thresholds::once(['at' => $session->at, 'proof' => [$session->proof()]]);
            }
        }

        return [];
    }
}
