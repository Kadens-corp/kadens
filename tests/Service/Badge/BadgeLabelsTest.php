<?php

declare(strict_types=1);

namespace App\Tests\Service\Badge;

use App\Entity\Badge;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Service\Badge\BadgeLabels;
use App\Service\UnitFormatter;
use PHPUnit\Framework\TestCase;

final class BadgeLabelsTest extends TestCase
{
    public function testThresholdsReadInTheBadgeUnit(): void
    {
        $labels = new BadgeLabels(new UnitFormatter());

        $assidu = (new Badge('assidu', BadgeFamily::TIER, BadgeRule::MEASURE, 'Assidu', 'Séances'))->setTiers([25, 50, 100, 250])->setUnit('séances');
        self::assertSame('Or · 100 séances', $labels->level($assidu, 3));
        self::assertSame('250 séances', $labels->threshold($assidu, 4));

        $costaud = (new Badge('costaud', BadgeFamily::TIER, BadgeRule::MEASURE, 'Costaud', 'Tonnage'))->setTiers([5000, 100000])->setUnit('t')->setUnitScale(1000);
        self::assertSame('5 t', $labels->threshold($costaud, 1));
        self::assertSame('100 t', $labels->threshold($costaud, 2));

        $strength = (new Badge('force', BadgeFamily::TIER, BadgeRule::PEAK, 'Force', 'Squat'))->setTiers([1.25])->setUnit('× poids de corps');
        self::assertSame('1,25 × poids de corps', $labels->threshold($strength, 1));

        $anniversary = new Badge('anniversaire', BadgeFamily::EVENT, BadgeRule::ANNIVERSARY, 'Anniversaire', 'Un an');
        self::assertSame('2 ans', $labels->level($anniversary, 2));
    }
}
