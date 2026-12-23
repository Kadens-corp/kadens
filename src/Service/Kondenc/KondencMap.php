<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use App\Enum\ActivityType;

/**
 * Le trajet de l'année, posé sur la carte de France (`kondenc/_france.html.twig`) :
 * une ligne droite entre deux villes, découpée en jambes, une par sport, chacune à
 * proportion de ses kilomètres. « Presque » s'arrête en chemin.
 *
 * Les constantes sont le repère du contour dessiné : une projection plate, juste à
 * l'échelle d'un pays.
 *
 * @phpstan-import-type City from KondencEquivalences
 * @phpstan-import-type RouteEquivalence from KondencEquivalences
 *
 * @phpstan-type Point array{name: string, x: float, y: float}
 * @phpstan-type Leg array{activity: ActivityType, x1: float, y1: float, x2: float, y2: float, start: float, share: float}
 * @phpstan-type Drawing array{from: Point, to: Point, legs: list<Leg>}
 */
final readonly class KondencMap
{
    private const float X_PER_DEGREE = 22.69;
    private const float X_ORIGIN = 113.5;
    private const float Y_PER_DEGREE = -33.0;
    private const float Y_ORIGIN = 1696.8;

    /**
     * @param RouteEquivalence                                 $route
     * @param list<array{activity: ActivityType, meters: int}> $sports
     *
     * @return Drawing
     */
    public function draw(array $route, array $sports): array
    {
        $from = $this->point($route['from']);
        $to = $this->point($route['to']);
        $total = array_sum(array_column($sports, 'meters'));
        $done = min(1.0, $total / $route['meters']);
        $x = static fn (float $part): float => round($from['x'] + ($to['x'] - $from['x']) * $part * $done, 1);
        $y = static fn (float $part): float => round($from['y'] + ($to['y'] - $from['y']) * $part * $done, 1);

        $legs = [];
        $start = 0.0;
        foreach ($sports as $sport) {
            if (0 === $sport['meters']) {
                continue;
            }
            $share = $sport['meters'] / $total;
            $legs[] = [
                'activity' => $sport['activity'],
                'x1' => $x($start),
                'y1' => $y($start),
                'x2' => $x($start + $share),
                'y2' => $y($start + $share),
                'start' => round($start, 3),
                'share' => round($share, 3),
            ];
            $start += $share;
        }

        return ['from' => $from, 'to' => $to, 'legs' => $legs];
    }

    /**
     * @param City $city
     *
     * @return Point
     */
    private function point(array $city): array
    {
        return [
            'name' => $city['name'],
            'x' => round(self::X_ORIGIN + self::X_PER_DEGREE * $city['lon'], 1),
            'y' => round(self::Y_ORIGIN + self::Y_PER_DEGREE * $city['lat'], 1),
        ];
    }
}
