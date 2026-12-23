<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Plusieurs choses le même jour, à Paris (#145) :
 * - `sessions` : au moins N séances qualifiantes (Double) ;
 * - `strength` + `activities` : une séance de muscu et une sortie de ces sports (Hybride).
 */
final class SameDayRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::SAME_DAY;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $params = new Params($badge->getParams());
        $count = $params->int('sessions');

        if (null !== $count) {
            $byDay = [];
            foreach ($facts->sessions as $session) {
                $byDay[$session->day()][] = $session;
                if (\count($byDay[$session->day()]) >= $count) {
                    return Thresholds::once([
                        'at' => $session->at,
                        'proof' => array_map(static fn ($s): string => $s->proof(), $byDay[$session->day()]),
                    ]);
                }
            }

            return [];
        }

        $types = $params->strings('activities');
        if ((int) $params->int('strength') < 1 || [] === $types) {
            return [];
        }

        $strength = [];
        foreach ($facts->sessions as $session) {
            if ($session->isStrength()) {
                $strength[$session->day()] ??= $session;
            }
        }

        $first = null;
        foreach ($facts->activities as $activity) {
            $session = $strength[$activity->day()] ?? null;
            if (null === $session || !$activity->isOneOf($types)) {
                continue;
            }
            $at = max($session->at, $activity->moment);
            if (null === $first || $at < $first['at']) {
                $first = ['at' => $at, 'proof' => [$session->proof(), $activity->proof()]];
            }
        }

        return Thresholds::once($first);
    }
}
