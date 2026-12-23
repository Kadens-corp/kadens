<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ce que pèsent, mesurent et grimpent les chiffres du KondenC (#142) : des
 * voitures, un trajet sur la carte de France, des sommets.
 *
 * Le catalogue est une donnée (`data/kondenc/equivalences.json`), en ajouter une
 * n'est pas du code. La longueur d'un trajet n'y est pas écrite : elle se calcule
 * à vol d'oiseau depuis les coordonnées, puisque c'est la ligne que la carte
 * trace.
 *
 * @phpstan-type City array{name: string, lat: float, lon: float}
 * @phpstan-type WeightEquivalence array{count: int, label: string}
 * @phpstan-type RouteEquivalence array{from: City, to: City, meters: int, almost: bool, times: int}
 * @phpstan-type SummitEquivalence array{name: string, count: float}
 * @phpstan-type Catalogue array{weights: list<array{kg: int, one: string, many: string}>, summits: list<array{meters: int, name: string}>, cities: array<string, array{float, float}>, routes: list<array{string, string}>}
 */
final class KondencEquivalences
{
    /** En dessous, l'unité est trop grosse pour faire image : on prend la précédente. */
    private const int MIN_COUNT = 10;

    /** À partir de cette part du trajet, on dit « presque ». */
    private const float ALMOST = 0.8;

    private const int EARTH_RADIUS_METERS = 6371000;

    /** @var Catalogue|null */
    private ?array $catalogue = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%/data/kondenc/equivalences.json')] private readonly string $file,
    ) {
    }

    /** @return WeightEquivalence|null */
    public function weight(float $kg): ?array
    {
        $chosen = null;
        foreach ($this->catalogue()['weights'] as $unit) {
            $count = (int) floor($kg / $unit['kg']);
            if ($count >= (null === $chosen ? 1 : self::MIN_COUNT)) {
                $chosen = ['count' => $count, 'label' => $count > 1 ? $unit['many'] : $unit['one']];
            }
        }

        return $chosen;
    }

    /**
     * Le plus long trajet parcouru, ou presque. Au-delà du dernier, on le compte
     * plusieurs fois.
     *
     * @return RouteEquivalence|null
     */
    public function route(int $meters): ?array
    {
        $chosen = null;
        foreach ($this->catalogue()['routes'] as [$from, $to]) {
            $length = $this->distance($from, $to);
            if ($meters >= $length * self::ALMOST && (null === $chosen || $length > $chosen['meters'])) {
                $chosen = [
                    'from' => $this->city($from),
                    'to' => $this->city($to),
                    'meters' => $length,
                    'almost' => $meters < $length,
                    'times' => max(1, intdiv($meters, $length)),
                ];
            }
        }

        return $chosen;
    }

    /** @return SummitEquivalence|null */
    public function summit(int $meters): ?array
    {
        $chosen = null;
        foreach ($this->catalogue()['summits'] as $summit) {
            if ($meters >= $summit['meters']) {
                $chosen = ['name' => $summit['name'], 'count' => round($meters / $summit['meters'], 1)];
            }
        }

        return $chosen;
    }

    /** @return City */
    private function city(string $name): array
    {
        [$lat, $lon] = $this->catalogue()['cities'][$name];

        return ['name' => $name, 'lat' => $lat, 'lon' => $lon];
    }

    private function distance(string $from, string $to): int
    {
        $a = $this->city($from);
        $b = $this->city($to);
        $lat = deg2rad($b['lat'] - $a['lat']);
        $lon = deg2rad($b['lon'] - $a['lon']);
        $h = sin($lat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($lon / 2) ** 2;

        return (int) round(2 * self::EARTH_RADIUS_METERS * asin(sqrt($h)));
    }

    /** @return Catalogue */
    private function catalogue(): array
    {
        if (null === $this->catalogue) {
            /** @var Catalogue $decoded */
            $decoded = json_decode((string) file_get_contents($this->file), true, flags: \JSON_THROW_ON_ERROR);
            $this->catalogue = $decoded;
        }

        return $this->catalogue;
    }
}
