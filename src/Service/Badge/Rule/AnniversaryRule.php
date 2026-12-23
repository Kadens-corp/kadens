<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Achievement;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Les années sur Kadens, depuis l'inscription (#145) : un seul badge, le
 * niveau compte les années (1 an, 2 ans...). Sans rétroactivité, seuls les
 * anniversaires qui tombent après le lancement se gagnent.
 */
final class AnniversaryRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::ANNIVERSARY;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $created = $facts->user->getCreatedAt();

        if (null === $created) {
            return [];
        }

        $signup = $created->setTimezone($facts->now->getTimezone())->setTime(0, 0);
        $achievements = [];

        for ($years = 1; ; ++$years) {
            $anniversary = $signup->modify(sprintf('+%d years', $years));
            if ($anniversary > $facts->now) {
                break;
            }
            if ($anniversary >= $facts->launch) {
                $achievements[] = new Achievement($years, $anniversary, []);
            }
        }

        return $achievements;
    }
}
