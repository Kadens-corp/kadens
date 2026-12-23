<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/** La séance d'un ami, copiée depuis le flux et faite le même jour que lui (#145). */
final class TwinRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::TWIN;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        foreach ($facts->sessions as $session) {
            if (null !== $session->copiedFromDay && $session->copiedFromDay === $session->day()) {
                return Thresholds::once(['at' => $session->at, 'proof' => [$session->proof()]]);
            }
        }

        return [];
    }
}
