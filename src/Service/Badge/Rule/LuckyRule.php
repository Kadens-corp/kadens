<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\BadgeFacts;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Une chance sur `odds` par séance qualifiante (#145).
 *
 * Le tirage est **déterministe** : un HMAC de l'uuid de la séance par un sel
 * secret (`APP_BADGES_SALT`). Réenregistrer la séance ne relance pas le dé, et
 * un recalcul (révocation, revérification du cron) retombe sur le même
 * résultat. Sans sel, personne ne gagne : le dépôt public permettrait sinon de
 * prédire les séances gagnantes.
 */
final class LuckyRule implements RuleEvaluator
{
    public function __construct(
        #[Autowire('%env(APP_BADGES_SALT)%')] private readonly string $salt,
    ) {
    }

    public function rule(): BadgeRule
    {
        return BadgeRule::LUCKY;
    }

    public function evaluate(Badge $badge, BadgeFacts $facts): array
    {
        $odds = (new Params($badge->getParams()))->int('odds') ?? 0;

        if ('' === $this->salt || $odds < 1) {
            return [];
        }

        foreach ($facts->sessions as $session) {
            if (self::draw($session->uuid, $this->salt) < 1 / $odds) {
                return Thresholds::once(['at' => $session->at, 'proof' => [$session->proof()]]);
            }
        }

        return [];
    }

    /** Un nombre dans [0, 1[, toujours le même pour une séance et un sel. */
    public static function draw(string $uuid, string $salt): float
    {
        return hexdec(substr(hash_hmac('sha256', $uuid, $salt), 0, 12)) / 0x1000000000000;
    }
}
