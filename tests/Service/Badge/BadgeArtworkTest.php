<?php

declare(strict_types=1);

namespace App\Tests\Service\Badge;

use App\Entity\Badge;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Service\Badge\BadgeArtwork;
use App\Service\Badge\BadgeCatalogue;
use PHPUnit\Framework\TestCase;

final class BadgeArtworkTest extends TestCase
{
    public function testEveryIdAndItsReferencesArePrefixedSoTwoCopiesNeverShareAClip(): void
    {
        $svg = '<svg><defs><clipPath id="n1"><path/></clipPath><linearGradient id="n1g"/></defs><g clip-path="url(#n1)" fill="url(#n1g)"><use href="#n1"/></g></svg>';

        $prefixed = BadgeArtwork::prefixIds($svg, 'b7-');

        self::assertStringContainsString('id="b7-n1"', $prefixed);
        self::assertStringContainsString('id="b7-n1g"', $prefixed);
        self::assertStringContainsString('url(#b7-n1)', $prefixed);
        self::assertStringContainsString('url(#b7-n1g)', $prefixed);
        self::assertStringContainsString('href="#b7-n1"', $prefixed);
        self::assertStringNotContainsString('"n1"', $prefixed);
    }

    public function testAStampCarriesTheDateOfTheWinAndAnAnniversaryItsYears(): void
    {
        $artwork = new BadgeArtwork(new BadgeCatalogue(\dirname(__DIR__, 3).'/data/badges', sys_get_temp_dir()));

        $stamp = new Badge('premier-pr', BadgeFamily::FEAT, BadgeRule::RECORD, 'Premier PR', 'Ton premier record');
        $won = (string) $artwork->raw($stamp, 1, new \DateTimeImmutable('2027-01-01 23:30', new \DateTimeZone('UTC')));
        self::assertStringContainsString('02 · 01 · 2027', $won, 'La date du gain, à l\'heure de Paris.');
        self::assertStringNotContainsString('{{date}}', (string) $artwork->raw($stamp));

        $anniversary = new Badge('anniversaire', BadgeFamily::EVENT, BadgeRule::ANNIVERSARY, 'Anniversaire', '1 an');
        self::assertStringContainsString('>3</text>', (string) $artwork->raw($anniversary, 3));
    }
}
