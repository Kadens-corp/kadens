<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Achievement;
use App\Service\Badge\Fact\BadgeFacts;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Un type de règle de badge personnel (#145). Une règle est **pure** : elle lit
 * les faits et rend ce qui est mérité, sans rien écrire ni lire en base. C'est
 * ce qui permet de tout recalculer à chaque évaluation, et donc de révoquer un
 * badge dont la preuve a disparu sans aucune logique de plus.
 */
#[AutoconfigureTag('app.badge_rule')]
interface RuleEvaluator
{
    public function rule(): BadgeRule;

    /** @return list<Achievement> du niveau 1 au plus haut mérité, chacun daté de sa preuve */
    public function evaluate(Badge $badge, BadgeFacts $facts): array;
}
