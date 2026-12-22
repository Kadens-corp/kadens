<?php

declare(strict_types=1);

namespace App\Tests\Service\Kondenc;

use App\Enum\ActivityType;
use App\Service\Kondenc\KondencMap;
use PHPUnit\Framework\TestCase;

final class KondencMapTest extends TestCase
{
    private const array ROUTE = [
        'from' => ['name' => 'Grenoble', 'lat' => 45.1885, 'lon' => 5.7245],
        'to' => ['name' => 'Paris', 'lat' => 48.8566, 'lon' => 2.3522],
        'meters' => 480000,
        'almost' => false,
        'times' => 1,
    ];

    public function testTheLegsFollowEachOtherUpToTheCity(): void
    {
        $drawing = (new KondencMap())->draw(self::ROUTE, [
            ['activity' => ActivityType::RUNNING, 'meters' => 360000],
            ['activity' => ActivityType::SWIMMING, 'meters' => 0],
            ['activity' => ActivityType::CYCLING, 'meters' => 240000],
        ]);

        self::assertCount(2, $drawing['legs'], 'Un sport sans kilomètre n\'a pas de jambe.');
        [$run, $ride] = $drawing['legs'];
        self::assertSame([$drawing['from']['x'], $drawing['from']['y']], [$run['x1'], $run['y1']]);
        self::assertSame([$run['x2'], $run['y2']], [$ride['x1'], $ride['y1']]);
        self::assertSame([$drawing['to']['x'], $drawing['to']['y']], [$ride['x2'], $ride['y2']], 'Au-delà de la distance, le tracé ne dépasse pas la ville.');
    }

    public function testAlmostStopsOnTheWay(): void
    {
        $drawing = (new KondencMap())->draw(['almost' => true] + self::ROUTE, [['activity' => ActivityType::RUNNING, 'meters' => 432000]]);

        $done = ($drawing['legs'][0]['x2'] - $drawing['from']['x']) / ($drawing['to']['x'] - $drawing['from']['x']);
        self::assertEqualsWithDelta(0.9, $done, 0.01);
    }
}
