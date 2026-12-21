<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Une page du site ouverte un jour donné, à l'heure de Paris (#145).
 *
 * Paramètres :
 * - `page` : la clé passée à `PageVisits::record()` ;
 * - `date` : « AAAA-MM-JJ », ou « MM-JJ » pour chaque année.
 *
 * Les deux sont obligatoires : un badge sans date se gagnerait à la première
 * ouverture venue, ce qui serait plus sûrement un oubli qu'un choix.
 */
final class VisitRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::VISIT;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $params = new Params($badge->getParams());
        $page = $params->string('page');
        $date = $params->string('date');

        if (null === $page || null === $date) {
            return [];
        }

        foreach ($facts->visits as $visit) {
            if ($page === $visit['page'] && \in_array($date, [$visit['at']->format('Y-m-d'), $visit['at']->format('m-d')], true)) {
                return Thresholds::once(['at' => $visit['at'], 'proof' => [$visit['proof']]]);
            }
        }

        return [];
    }
}
