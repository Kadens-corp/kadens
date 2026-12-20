<?php

declare(strict_types=1);

namespace App\Tests\Service\Badge;

use App\Service\Badge\BadgeArtwork;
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
}
