<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/** Une séance qualifiante chaque jour, `days` jours d'affilée (#145). */
final class StreakDaysRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::STREAK_DAYS;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $days = (new Params($badge->getParams()))->int('days') ?? 0;

        if ($days < 1) {
            return [];
        }

        $streak = [];
        $lastDay = null;
        foreach ($facts->sessions as $session) {
            $day = $session->day();
            if ($day === $lastDay) {
                continue;
            }

            $isNext = null !== $lastDay && (new \DateTimeImmutable($lastDay))->modify('+1 day')->format('Y-m-d') === $day;
            $streak = $isNext ? [...$streak, $session->proof()] : [$session->proof()];
            $lastDay = $day;

            if (\count($streak) >= $days) {
                return Thresholds::once(['at' => $session->at, 'proof' => $streak]);
            }
        }

        return [];
    }
}
