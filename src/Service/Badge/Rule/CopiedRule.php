<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/** Une de tes séances faites, copiée par un ami depuis le flux (#145). */
final class CopiedRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::COPIED;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $first = $facts->copiesByFriends[0] ?? null;

        return Thresholds::once(null === $first ? null : ['at' => $first['at'], 'proof' => [$first['proof']]]);
    }
}
