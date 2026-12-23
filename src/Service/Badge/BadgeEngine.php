<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;
use App\Service\Badge\Rule\ProgressRule;
use App\Service\Badge\Rule\RuleEvaluator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Passe les faits d'une personne dans la règle de chaque badge personnel (#145).
 * Pur : ne lit ni n'écrit la base, `BadgeAwarder` s'en charge.
 */
final class BadgeEngine
{
    /** @var array<string, RuleEvaluator> */
    private array $rules = [];

    /** @param iterable<RuleEvaluator> $rules */
    public function __construct(#[AutowireIterator('app.badge_rule')] iterable $rules)
    {
        foreach ($rules as $rule) {
            $this->rules[$rule->rule()->value] = $rule;
        }
    }

    /** Où en est la mesure d'un badge à seuils, null pour un badge qui n'en a pas. */
    public function progress(Badge $badge, BadgeFacts $facts): ?float
    {
        $rule = $this->rules[$badge->getRule()->value] ?? null;

        return $rule instanceof ProgressRule ? $rule->progress($badge, $facts) : null;
    }

    public function supports(BadgeRule $rule): bool
    {
        return isset($this->rules[$rule->value]);
    }

    /**
     * @param list<Badge> $badges
     *
     * @return array<string, list<Achievement>> par clé de badge, les badges sans mérite absents
     */
    public function evaluate(array $badges, BadgeFacts $facts): array
    {
        // Une collection se juge sur ce que les autres badges donnent : en dernier.
        $collections = array_filter($badges, static fn (Badge $b): bool => BadgeRule::COLLECTION === $b->getRule());
        $others = array_filter($badges, static fn (Badge $b): bool => BadgeRule::COLLECTION !== $b->getRule());

        $achievements = $this->earned($others, $facts);

        return $achievements + $this->earned($collections, $facts->withAchievements($achievements));
    }

    /**
     * @param array<Badge> $badges
     *
     * @return array<string, list<Achievement>>
     */
    private function earned(array $badges, BadgeFacts $facts): array
    {
        $achievements = [];
        foreach ($badges as $badge) {
            $rule = $this->rules[$badge->getRule()->value] ?? null;
            if (null === $rule || !$badge->getFamily()->isPersonal()) {
                continue;
            }
            $earned = $rule->evaluate($badge, $facts);
            if ([] !== $earned) {
                $achievements[$badge->getBadgeKey()] = $earned;
            }
        }

        return $achievements;
    }
}
