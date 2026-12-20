<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Une séance après au moins `days` jours sans séance (#145). On fête le
 * retour, on ne reproche pas la pause : il faut une séance avant, la toute
 * première séance d'un compte n'est pas un retour. Celle d'avant le lancement
 * compte comme point de départ.
 */
final class ComebackRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::COMEBACK;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $days = (new Params($badge->getParams()))->int('days') ?? 0;

        if ($days < 1) {
            return [];
        }

        $previous = $facts->lastSessionBeforeLaunch;
        foreach ($facts->sessions as $session) {
            if (null !== $previous && $session->at->getTimestamp() - $previous->getTimestamp() >= $days * 86400) {
                return Thresholds::once(['at' => $session->at, 'proof' => [$session->proof()]]);
            }
            $previous = $session->at;
        }

        return [];
    }
}
