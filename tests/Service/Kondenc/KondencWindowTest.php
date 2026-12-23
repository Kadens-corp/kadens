<?php

declare(strict_types=1);

namespace App\Tests\Service\Kondenc;

use App\Service\Kondenc\KondencWindow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KondencWindowTest extends TestCase
{
    #[DataProvider('moments')]
    public function testWhichYearIsToldAndWhen(string $utc, ?int $year): void
    {
        self::assertSame($year, (new KondencWindow(new \DateTimeImmutable($utc, new \DateTimeZone('UTC'))))->current()?->year);
    }

    /** @return iterable<string, array{string, int|null}> */
    public static function moments(): iterable
    {
        yield 'la veille de l\'ouverture' => ['2026-12-14 22:59', null];
        yield 'le 15 à minuit, heure de Paris' => ['2026-12-14 23:00', 2026];
        yield 'le 31 au soir' => ['2026-12-31 22:59', 2026];
        yield 'le Nouvel An garde l\'année finie' => ['2026-12-31 23:00', 2026];
        yield 'le 31 janvier au soir' => ['2027-01-31 22:59', 2026];
        yield 'le 1er février, fermé' => ['2027-01-31 23:00', null];
        yield 'en été, fermé' => ['2027-07-01 12:00', null];
        yield 'l\'édition suivante' => ['2027-12-20 12:00', 2027];
    }

    #[DataProvider('modes')]
    public function testTheSettingGoesBeforeTheCalendar(string $mode, ?int $inDecember, ?int $inSummer): void
    {
        self::assertSame($inDecember, (new KondencWindow(new \DateTimeImmutable('2026-12-20 12:00'), $mode))->current()?->year);
        self::assertSame($inSummer, (new KondencWindow(new \DateTimeImmutable('2027-07-01 12:00'), $mode))->current()?->year);
    }

    /** @return iterable<string, array{string, int|null, int|null}> */
    public static function modes(): iterable
    {
        yield 'fermé' => ['off', null, null];
        yield 'ouvert' => ['on', 2026, 2027];
        yield 'calendrier' => ['auto', 2026, null];
        yield 'vide' => ['', 2026, null];
        yield 'faute de frappe' => ['oui-oui', 2026, null];
    }

    public function testTheWindowNeverLooksBeyondToday(): void
    {
        $december = (new KondencWindow(new \DateTimeImmutable('2026-12-20 12:00')))->current();
        $january = (new KondencWindow(new \DateTimeImmutable('2027-01-10 12:00')))->current();

        self::assertSame('2026-12-20', $december?->period->end->format('Y-m-d'));
        self::assertTrue($december->ongoing);
        self::assertSame('2026-01-01', $january?->period->start?->format('Y-m-d'));
        self::assertSame('2026-12-31', $january->period->end->format('Y-m-d'));
        self::assertFalse($january->ongoing);
    }

    public function testOnlyTheFirstEditionIsABeta(): void
    {
        self::assertTrue((new KondencWindow(new \DateTimeImmutable('2027-01-10')))->current()?->beta);
        self::assertFalse((new KondencWindow(new \DateTimeImmutable('2027-12-20')))->current()?->beta);
    }
}
