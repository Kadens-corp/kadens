<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Tous les badges d'une liste gagnés (#145), daté du dernier.
 *
 * Paramètre : `keys`, les clés des badges à réunir. La liste est écrite et pas
 * déduite du catalogue : un badge ajouté plus tard ne doit pas retirer celui-ci
 * à qui l'a déjà. `BadgeEngine` passe cette règle en dernier, sur ce que les
 * autres viennent de donner ; une collection n'en compte donc pas une autre.
 */
final class CollectionRule implements RuleEvaluator
{
    public function rule(): BadgeRule
    {
        return BadgeRule::COLLECTION;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $keys = (new Params($badge->getParams()))->strings('keys');
        $last = null;
        $proof = [];

        foreach ($keys as $key) {
            $first = $facts->achievements[$key][0] ?? null;
            if (null === $first) {
                return [];
            }
            $last = null === $last || $first->at > $last ? $first->at : $last;
            $proof[] = 'badge:'.$key;
        }

        return Thresholds::once(null === $last ? null : ['at' => $last, 'proof' => $proof]);
    }
}
