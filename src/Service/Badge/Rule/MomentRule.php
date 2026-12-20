<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Une séance (ou une sortie) à un moment (#145), jugée sur son **début réel**
 * à l'heure de Paris, jamais sur sa date prévue. Une séance sans heure connue
 * (cochée faite sans suivi ni série datée) ne gagne aucun badge de ce type.
 *
 * Paramètres, tous facultatifs et cumulables :
 * - `date` : « MM-JJ » ;
 * - `day` : `easter`, `friday_13`, `first_wednesday_june`, `full_moon`, `birthday` ;
 * - `from`, `to` : plage horaire « HH:MM » ;
 * - `palindrome` : heure qui se lit dans les deux sens ;
 * - `activities` : la sortie importée d'un de ces sports, au lieu d'une séance ;
 * - `minDistanceM` : avec `activities`, une distance minimale.
 */
final class MomentRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::MOMENT;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $params = new Params($badge->getParams());
        $activities = $params->strings('activities');

        if ([] !== $activities) {
            $minDistance = $params->float('minDistanceM') ?? 0;
            foreach ($facts->activities as $activity) {
                if ($activity->isOneOf($activities)
                    && ($activity->distanceMeters ?? 0) >= $minDistance
                    && $this->matches($params, $activity->moment, $facts)) {
                    return Thresholds::once(['at' => $activity->moment, 'proof' => [$activity->proof()]]);
                }
            }

            return [];
        }

        foreach ($facts->sessions as $session) {
            if (null !== $session->moment && $this->matches($params, $session->moment, $facts)) {
                return Thresholds::once(['at' => $session->moment, 'proof' => [$session->proof()]]);
            }
        }

        return [];
    }

    private function matches(Params $params, \DateTimeImmutable $local, BadgeFacts $facts): bool
    {
        $date = $params->string('date');
        if (null !== $date && $date !== $local->format('m-d')) {
            return false;
        }

        $day = $params->string('day');
        if (null !== $day && !SpecialDays::matches($day, $local, $facts->user->getBirthDate())) {
            return false;
        }

        if ($params->bool('palindrome') && !SpecialDays::isPalindromeTime($local)) {
            return false;
        }

        return TimeWindow::contains($local, $params->string('from'), $params->string('to'));
    }
}
