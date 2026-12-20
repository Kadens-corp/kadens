<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Block;
use App\Entity\LoggedExercise;
use App\Entity\PrescribedExercise;
use App\Enum\BlockRole;
use PHPUnit\Framework\TestCase;

final class LoggedExerciseTest extends TestCase
{
    public function testTheBlockRoleIsFrozenWhenTheLinkIsSetAndSurvivesItsLoss(): void
    {
        $block = (new Block())->setRole(BlockRole::WARMUP);
        $prescribed = new PrescribedExercise();
        $block->addPrescribedExercise($prescribed);

        $logged = (new LoggedExercise())->setSourcePrescribedExercise($prescribed);

        self::assertSame(BlockRole::WARMUP, $logged->getBlockRole());
        self::assertFalse($logged->isTraining());

        // La séance prévue est retouchée après coup : le lien tombe, la partie reste.
        $logged->setSourcePrescribedExercise(null);

        self::assertSame(BlockRole::WARMUP, $logged->getBlockRole());
        self::assertFalse($logged->isTraining());
    }

    public function testAnExerciseOutsideAnyBlockCountsAsTraining(): void
    {
        self::assertTrue((new LoggedExercise())->isTraining());
    }
}
