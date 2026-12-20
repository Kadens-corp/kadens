<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Enum\TargetArea;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Tout couvrir dans une même semaine ISO (#145), paramètre `of` :
 * - `areas` : les 17 zones du corps (`TargetArea`) touchées en séries de travail ;
 * - `activities` (+ `activities`) : une sortie de chacun de ces sports.
 */
final class WeekCoverageRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::WEEK_COVERAGE;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $params = new Params($badge->getParams());

        return match ($params->string('of')) {
            'areas' => $this->areas($facts),
            'activities' => $this->activities($facts, $params->strings('activities')),
            default => [],
        };
    }

    /** @return list<\App\Service\Badge\Achievement> */
    private function areas(BadgeFacts $facts): array
    {
        $all = \count(TargetArea::cases());
        $weeks = [];
        foreach ($facts->sessions as $session) {
            $week = $session->at->format('o-W');
            foreach ($session->sets as $set) {
                foreach ($set->areas as $area) {
                    $weeks[$week]['areas'][$area] = true;
                }
            }
            $weeks[$week]['proof'][] = $session->proof();

            if (\count($weeks[$week]['areas'] ?? []) >= $all) {
                return Thresholds::once(['at' => $session->at, 'proof' => $weeks[$week]['proof']]);
            }
        }

        return [];
    }

    /**
     * @param list<string> $types
     *
     * @return list<\App\Service\Badge\Achievement>
     */
    private function activities(BadgeFacts $facts, array $types): array
    {
        if ([] === $types) {
            return [];
        }

        $weeks = [];
        foreach ($facts->activities as $activity) {
            if (null === $activity->type || !$activity->isOneOf($types)) {
                continue;
            }
            $week = $activity->moment->format('o-W');
            $weeks[$week]['types'][$activity->type->value] = true;
            $weeks[$week]['proof'][] = $activity->proof();

            if (\count($weeks[$week]['types']) >= \count(array_unique($types))) {
                return Thresholds::once(['at' => $activity->moment, 'proof' => $weeks[$week]['proof']]);
            }
        }

        return [];
    }
}
