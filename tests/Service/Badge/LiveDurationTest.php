<?php

declare(strict_types=1);

namespace App\Tests\Service\Badge;

use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\ScheduledWorkout;
use App\Service\Badge\LiveDuration;
use PHPUnit\Framework\TestCase;

final class LiveDurationTest extends TestCase
{
    public function testASessionLeftOpenForDaysOnlyCountsItsActivePart(): void
    {
        $start = new \DateTimeImmutable('2026-12-02 11:00:00');
        $session = $this->session($start, $start->modify('+5 days'), [
            $start->modify('+3 minutes'),
            $start->modify('+6 minutes'),
            $start->modify('+5 days -10 seconds'),
        ]);

        self::assertSame(6 * 60 + LiveDuration::MAX_GAP, LiveDuration::of($session));
    }

    public function testANormalSessionCountsUpToItsLastSet(): void
    {
        $start = new \DateTimeImmutable('2026-12-02 18:00:00');
        $session = $this->session($start, $start->modify('+50 minutes'), [
            $start->modify('+10 minutes'),
            $start->modify('+25 minutes'),
            $start->modify('+42 minutes'),
        ]);

        self::assertSame(42 * 60, LiveDuration::of($session));
    }

    public function testWithoutAnyDatedSetTheRawDurationIsCapped(): void
    {
        $start = new \DateTimeImmutable('2026-12-02 18:00:00');

        self::assertSame(LiveDuration::MAX_WITHOUT_SETS, LiveDuration::of($this->session($start, $start->modify('+2 days'), [])));
        self::assertNull(LiveDuration::of(new ScheduledWorkout()));
    }

    /** L'import d'un historique date chaque série du début de la séance : ce n'est pas une mesure. */
    public function testSetsStampedAtTheStartAreNotDated(): void
    {
        $start = new \DateTimeImmutable('2026-07-14 09:05:05');

        self::assertSame(63 * 60, LiveDuration::of($this->session($start, $start->modify('+63 minutes'), [$start, $start, $start])));
    }

    /** @param list<\DateTimeImmutable> $sets */
    private function session(\DateTimeImmutable $start, \DateTimeImmutable $end, array $sets): ScheduledWorkout
    {
        $session = (new ScheduledWorkout())->setStartedAt($start)->setEndedAt($end);
        $logged = new LoggedExercise();
        foreach ($sets as $i => $at) {
            $logged->addLoggedSet((new LoggedSet())->setPosition($i)->setReps(10)->setCompletedAt($at));
        }
        $session->addLoggedExercise($logged);

        return $session;
    }
}
