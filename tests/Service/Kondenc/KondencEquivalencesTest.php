<?php

declare(strict_types=1);

namespace App\Tests\Service\Kondenc;

use App\Service\Kondenc\KondencEquivalences;
use PHPUnit\Framework\TestCase;

final class KondencEquivalencesTest extends TestCase
{
    private KondencEquivalences $equivalences;

    protected function setUp(): void
    {
        $this->equivalences = new KondencEquivalences(\dirname(__DIR__, 3).'/data/kondenc/equivalences.json');
    }

    public function testAWeightIsToldInTheBiggestUnitThatStillMakesAPicture(): void
    {
        self::assertSame(['count' => 27, 'label' => 'voitures'], $this->equivalences->weight(32400));
        self::assertSame(['count' => 1, 'label' => 'moto'], $this->equivalences->weight(250));
        self::assertNull($this->equivalences->weight(50));
    }

    public function testARouteCanBeAlmostDoneOrDoneSeveralTimes(): void
    {
        $almost = $this->equivalences->route(412000);
        self::assertSame(['Grenoble', 'Paris', true, 1], [$almost['from']['name'] ?? null, $almost['to']['name'] ?? null, $almost['almost'] ?? null, $almost['times'] ?? null]);

        $twice = $this->equivalences->route(2500000);
        self::assertSame(2, $twice['times'] ?? null);
        self::assertNull($this->equivalences->route(5000));
    }

    public function testASummitNeedsToBeReached(): void
    {
        self::assertSame(['name' => 'Mont Blanc', 'count' => 1.3], $this->equivalences->summit(6120));
        self::assertNull($this->equivalences->summit(800));
    }

    /** Une ville mal orthographiée dans un trajet ne doit pas se voir en prod. */
    public function testEveryRouteOfTheCatalogueLeadsSomewhere(): void
    {
        /** @var array{cities: array<string, mixed>, routes: list<array{string, string}>} $data */
        $data = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/data/kondenc/equivalences.json'), true);

        foreach ($data['routes'] as $route) {
            self::assertArrayHasKey($route[0], $data['cities']);
            self::assertArrayHasKey($route[1], $data['cities']);
        }
    }
}
