<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Une séance qui remplit une condition (#145), une seule par badge :
 * - `feeling` : ressenti exact, de 1 à 5 ;
 * - `liveMinutes` : durée suivie en direct, à la minute près ;
 * - `tonnageMultipleKg` : tonnage tombant pile sur un multiple.
 */
final class SessionRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::SESSION;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $params = new Params($badge->getParams());
        $feeling = $params->int('feeling');
        $minutes = $params->int('liveMinutes');
        $multiple = $params->float('tonnageMultipleKg');

        if (null === $feeling && null === $minutes && null === $multiple) {
            return [];
        }

        foreach ($facts->sessions as $session) {
            if (null !== $feeling && $feeling !== $session->feeling) {
                continue;
            }
            if (null !== $minutes && (null === $session->liveSeconds || intdiv($session->liveSeconds, 60) !== $minutes)) {
                continue;
            }
            if (null !== $multiple) {
                $tonnage = round($session->tonnageKg(), 2);
                if ($tonnage <= 0 || $multiple <= 0 || 0.0 !== fmod($tonnage, $multiple)) {
                    continue;
                }
            }

            return Thresholds::once(['at' => $session->at, 'proof' => [$session->proof()]]);
        }

        return [];
    }
}
