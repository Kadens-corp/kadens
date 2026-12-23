<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;
use App\Service\Badge\Fact\SessionFact;

/**
 * Le cumul d'une mesure jusqu'aux seuils du badge (#145). Paramètre `measure` :
 *
 * - `sessions` : séances qualifiantes ;
 * - `tonnage` : kg soulevés en séries de travail ;
 * - `reps` (`refKeys`) : répétitions sur ces exercices ;
 * - `hold` (`refKeys`) : secondes tenues sur ces exercices ;
 * - `working_sets` : séries de travail ;
 * - `distinct_exercises` : exercices différents pratiqués ;
 * - `live_time` : secondes suivies en direct ;
 * - `distance`, `elevation` (`activities` facultatif) : mètres des sorties importées ;
 * - `plan_weeks` : semaines de plan tenues à 100 % ;
 * - `sessions_at` (`from`, `to`) : séances commencées dans la plage horaire.
 */
final class MeasureRule implements RuleEvaluator, ProgressRule
{
    public function rule(): BadgeRule
    {
        return BadgeRule::MEASURE;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        return Thresholds::reach($badge, $this->points($badge, $facts));
    }

    public function progress(Badge $badge, BadgeFacts $facts): float
    {
        $points = $this->points($badge, $facts);

        return [] === $points ? 0.0 : $points[array_key_last($points)]['value'];
    }

    /** @return list<array{at: \DateTimeImmutable, value: float, proof: list<string>}> */
    private function points(Badge $badge, BadgeFacts $facts): array
    {
        $params = new Params($badge->getParams());

        return match ($params->string('measure')) {
            'sessions' => $this->sum($facts, static fn (SessionFact $s): float => 1),
            'tonnage' => $this->sum($facts, static fn (SessionFact $s): float => $s->tonnageKg()),
            'reps' => $this->sum($facts, static fn (SessionFact $s): float => self::onExercises($s, $params->strings('refKeys'), 'reps')),
            'hold' => $this->sum($facts, static fn (SessionFact $s): float => self::onExercises($s, $params->strings('refKeys'), 'hold')),
            'working_sets' => $this->sum($facts, static fn (SessionFact $s): float => \count($s->sets)),
            'live_time' => $this->sum($facts, static fn (SessionFact $s): float => $s->liveSeconds ?? 0),
            'sessions_at' => $this->sum($facts, static fn (SessionFact $s): float => null !== $s->moment && TimeWindow::contains($s->moment, $params->string('from'), $params->string('to')) ? 1 : 0),
            'distinct_exercises' => $this->distinctExercises($facts),
            'distance' => $this->activities($facts, $params->strings('activities'), 'distance'),
            'elevation' => $this->activities($facts, $params->strings('activities'), 'elevation'),
            'plan_weeks' => $this->planWeeks($facts),
            default => [],
        };
    }

    /**
     * @param callable(SessionFact): float $amount
     *
     * @return list<array{at: \DateTimeImmutable, value: float, proof: list<string>}>
     */
    private function sum(BadgeFacts $facts, callable $amount): array
    {
        $total = 0.0;
        $points = [];
        foreach ($facts->sessions as $session) {
            $add = $amount($session);
            if ($add <= 0) {
                continue;
            }
            $total += $add;
            $points[] = ['at' => $session->at, 'value' => $total, 'proof' => [$session->proof()]];
        }

        return $points;
    }

    /** @param list<string> $refKeys */
    private static function onExercises(SessionFact $session, array $refKeys, string $what): float
    {
        $total = 0;
        foreach ($session->sets as $set) {
            if ($set->isOneOf($refKeys)) {
                $total += 'reps' === $what ? ($set->reps ?? 0) : ($set->durationSeconds ?? 0);
            }
        }

        return $total;
    }

    /** @return list<array{at: \DateTimeImmutable, value: float, proof: list<string>}> */
    private function distinctExercises(BadgeFacts $facts): array
    {
        $seen = [];
        $points = [];
        foreach ($facts->sessions as $session) {
            $before = \count($seen);
            foreach ($session->distinctExerciseIds() as $id) {
                $seen[$id] = true;
            }
            if (\count($seen) > $before) {
                $points[] = ['at' => $session->at, 'value' => (float) \count($seen), 'proof' => [$session->proof()]];
            }
        }

        return $points;
    }

    /**
     * @param list<string> $types
     *
     * @return list<array{at: \DateTimeImmutable, value: float, proof: list<string>}>
     */
    private function activities(BadgeFacts $facts, array $types, string $what): array
    {
        $total = 0.0;
        $points = [];
        foreach ($facts->activities as $activity) {
            $add = 'distance' === $what ? ($activity->distanceMeters ?? 0) : ($activity->elevationMeters ?? 0);
            if ($add <= 0 || !$activity->isOneOf($types)) {
                continue;
            }
            $total += $add;
            $points[] = ['at' => $activity->moment, 'value' => $total, 'proof' => [$activity->proof()]];
        }

        return $points;
    }

    /** @return list<array{at: \DateTimeImmutable, value: float, proof: list<string>}> */
    private function planWeeks(BadgeFacts $facts): array
    {
        $points = [];
        foreach ($facts->heldPlanWeeks as $index => $week) {
            $points[] = ['at' => $week['at'], 'value' => (float) ($index + 1), 'proof' => $week['proof']];
        }

        return $points;
    }
}
