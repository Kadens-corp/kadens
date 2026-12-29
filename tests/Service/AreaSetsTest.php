<?php

namespace App\Tests\Service;

use App\Entity\Exercise;
use App\Enum\TargetArea;
use App\Service\AreaSets;
use App\Service\UnitFormatter;
use PHPUnit\Framework\TestCase;

/** La règle du comptage par muscle (#151) : 1 pour un principal, 0,5 pour un secondaire. */
final class AreaSetsTest extends TestCase
{
    public function testAPrimaryMuscleGetsTheWholeSetAndASecondaryHalfOfIt(): void
    {
        $bench = $this->exercise([TargetArea::CHEST, TargetArea::TRICEPS, TargetArea::SHOULDERS], [TargetArea::CHEST]);
        $dips = $this->exercise([TargetArea::TRICEPS, TargetArea::CHEST], [TargetArea::TRICEPS, TargetArea::CHEST]);

        self::assertSame(
            ['chest' => 4.0, 'triceps' => 2.0, 'shoulders' => 2.0],
            (new AreaSets())->tally([[$bench, 4]])['setsByArea'],
        );
        self::assertSame(
            ['chest' => 5.0, 'triceps' => 3.5, 'shoulders' => 1.5],
            (new AreaSets())->tally([[$bench, 3], [$dips, 2]])['setsByArea'],
        );
    }

    /** Un exercice dont les rôles n'ont jamais été précisés compte comme avant. */
    public function testWithoutDeclaredRolesEveryMuscleIsPrimary(): void
    {
        $exercise = $this->exercise([TargetArea::BACK, TargetArea::BICEPS], null);

        self::assertSame(['back' => 2.0, 'biceps' => 2.0], (new AreaSets())->tally([[$exercise, 2]])['setsByArea']);
    }

    /** Supprimé depuis ou sans zone : les séries se comptent à part, entières. */
    public function testSetsNoMuscleReceivesAreCountedApart(): void
    {
        $tally = (new AreaSets())->tally([[null, 2], [$this->exercise([], null), 3], [null, 0]]);

        self::assertSame(['setsByArea' => [], 'unmappedSets' => 5], $tally);
    }

    public function testHalfSetsReadInFrench(): void
    {
        $units = new UnitFormatter();

        self::assertSame(
            ['0,5 série', '1 série', '1,5 série', '2 séries', '10 séries', '12,5 séries'],
            array_map($units->sets(...), [0.5, 1.0, 1.5, 2.0, 10.0, 12.5]),
        );
    }

    /**
     * @param list<TargetArea>      $areas
     * @param list<TargetArea>|null $primary
     */
    private function exercise(array $areas, ?array $primary): Exercise
    {
        return (new Exercise())->setTargetAreas($areas)->setPrimaryAreas($primary);
    }
}
