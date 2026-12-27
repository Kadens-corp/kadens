<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Exercise;
use App\Enum\TargetArea;
use PHPUnit\Framework\TestCase;

final class ExerciseTest extends TestCase
{
    public function testWithoutAnyRoleEveryAreaIsPrimary(): void
    {
        $exercise = (new Exercise())->setTargetAreas([TargetArea::CHEST, TargetArea::TRICEPS]);

        self::assertSame([TargetArea::CHEST, TargetArea::TRICEPS], $exercise->getPrimaryAreas());
        self::assertSame([], $exercise->getSecondaryAreas());
    }

    public function testSeveralAreasCanBePrimary(): void
    {
        $exercise = (new Exercise())
            ->setTargetAreas([TargetArea::GLUTES, TargetArea::BACK, TargetArea::HAMSTRINGS])
            ->setPrimaryAreas([TargetArea::HAMSTRINGS, TargetArea::GLUTES]);

        self::assertSame([TargetArea::GLUTES, TargetArea::HAMSTRINGS], $exercise->getPrimaryAreas());
        self::assertSame([TargetArea::BACK], $exercise->getSecondaryAreas());
    }

    /** Retirer le muscle principal ne laisse jamais un exercice sans principal. */
    public function testAPrimaryAreaNoLongerTrainedIsForgotten(): void
    {
        $exercise = (new Exercise())
            ->setTargetAreas([TargetArea::CHEST, TargetArea::TRICEPS])
            ->setPrimaryAreas([TargetArea::CHEST])
            ->setTargetAreas([TargetArea::TRICEPS]);

        self::assertSame([TargetArea::TRICEPS], $exercise->getPrimaryAreas());
    }

    public function testAnExerciseWithoutAreaHasNoPrimary(): void
    {
        self::assertSame([], (new Exercise())->setTargetAreas(null)->getPrimaryAreas());
    }
}
