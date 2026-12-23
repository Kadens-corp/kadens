<?php

declare(strict_types=1);

namespace App\Tests\Service\Badge;

use App\Entity\Badge;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Enum\TargetArea;
use App\Service\Badge\Achievement;
use App\Service\Badge\BadgeEngine;
use App\Service\Badge\Rule\CollectionRule;
use App\Service\Badge\Rule\ComebackRule;
use App\Service\Badge\Rule\LuckyRule;
use App\Service\Badge\Rule\MeasureRule;
use App\Service\Badge\Rule\MomentRule;
use App\Service\Badge\Rule\PeakRule;
use App\Service\Badge\Rule\RecordRule;
use App\Service\Badge\Rule\RepeatWorkoutRule;
use App\Service\Badge\Rule\SameDayRule;
use App\Service\Badge\Rule\SessionRule;
use App\Service\Badge\Rule\SetRule;
use App\Service\Badge\Rule\SpecialDays;
use App\Service\Badge\Rule\StreakDaysRule;
use App\Service\Badge\Rule\TimeWindow;
use App\Service\Badge\Rule\VisitRule;
use App\Service\Badge\Rule\WeekCoverageRule;
use PHPUnit\Framework\TestCase;

/**
 * Les règles des badges (#145), sur des faits écrits à la main : elles sont
 * pures, aucune base n'est nécessaire pour dire ce qu'elles méritent.
 */
final class BadgeRulesTest extends TestCase
{
    public function testAPageOnlyCountsOnTheGivenDay(): void
    {
        $rule = new VisitRule();
        $facts = (new FactsBuilder())->visit('2027-03-02 00:10', 'journal')->build();

        self::assertCount(1, $rule->evaluate(FactsBuilder::badge(BadgeRule::VISIT, ['page' => 'journal', 'date' => '2027-03-02']), $facts));
        self::assertCount(1, $rule->evaluate(FactsBuilder::badge(BadgeRule::VISIT, ['page' => 'journal', 'date' => '03-02']), $facts));
        self::assertSame([], $rule->evaluate(FactsBuilder::badge(BadgeRule::VISIT, ['page' => 'journal', 'date' => '2027-03-01']), $facts));
        self::assertSame([], $rule->evaluate(FactsBuilder::badge(BadgeRule::VISIT, ['page' => 'autre', 'date' => '2027-03-02']), $facts));
        self::assertSame([], $rule->evaluate(FactsBuilder::badge(BadgeRule::VISIT, ['page' => 'journal']), $facts), 'Sans date, personne ne gagne.');
    }

    public function testACollectionIsWonWithTheLastOfItsBadgesWhateverTheOrder(): void
    {
        $engine = new BadgeEngine([new CollectionRule(), new MomentRule()]);
        $collection = new Badge('tout', BadgeFamily::FEAT, BadgeRule::COLLECTION, 'Tout', 'Tout');
        $collection->setParams(['keys' => ['un', 'deux']]);
        $one = (new Badge('un', BadgeFamily::EVENT, BadgeRule::MOMENT, 'Un', 'Un'))->setParams(['date' => '03-05']);
        $two = (new Badge('deux', BadgeFamily::EVENT, BadgeRule::MOMENT, 'Deux', 'Deux'))->setParams(['date' => '03-02']);

        $half = (new FactsBuilder())->session('2027-03-02 18:00')->build();
        self::assertArrayNotHasKey('tout', $engine->evaluate([$collection, $one, $two], $half));

        $full = (new FactsBuilder())->session('2027-03-02 18:00')->session('2027-03-05 18:00')->build();
        $won = $engine->evaluate([$collection, $one, $two], $full)['tout'] ?? [];
        self::assertSame([1], self::levels($won));
        self::assertSame('2027-03-05', $won[0]->at->format('Y-m-d'));
    }

    public function testEachTierIsWonAtTheSessionThatCrossesItWithItsOwnDate(): void
    {
        $facts = (new FactsBuilder())
            ->session('2026-12-02 18:00')
            ->session('2026-12-03 18:00')
            ->session('2026-12-05 18:00')
            ->build();

        $won = (new MeasureRule())->evaluate(FactsBuilder::badge(BadgeRule::MEASURE, ['measure' => 'sessions'], [1, 3, 10]), $facts);

        self::assertSame([1, 2], self::levels($won));
        self::assertSame('2026-12-02', $won[0]->at->format('Y-m-d'));
        self::assertSame('2026-12-05', $won[1]->at->format('Y-m-d'), 'Le niveau 2 garde la date de la séance qui l\'a fait passer.');
    }

    public function testTonnageCountsOnlyLoadedSets(): void
    {
        $facts = (new FactsBuilder())
            ->session('2026-12-02 18:00', [FactsBuilder::set(1, reps: 10, kg: 100), FactsBuilder::set(2, reps: 20)])
            ->build();

        $won = (new MeasureRule())->evaluate(FactsBuilder::badge(BadgeRule::MEASURE, ['measure' => 'tonnage'], [1000, 1001]), $facts);

        self::assertSame([1], self::levels($won));
    }

    public function testRepsOnlyCountTheListedExercises(): void
    {
        $facts = (new FactsBuilder())
            ->session('2026-12-02 18:00', [FactsBuilder::set(1, 'traction', reps: 8), FactsBuilder::set(2, 'pompe', reps: 30)])
            ->build();

        $won = (new MeasureRule())->evaluate(FactsBuilder::badge(BadgeRule::MEASURE, ['measure' => 'reps', 'refKeys' => ['traction']], [8, 9]), $facts);

        self::assertSame([1], self::levels($won));
    }

    public function testSessionsAtCountsOnlyTheTimeWindow(): void
    {
        $facts = (new FactsBuilder())
            ->session('2026-12-02 06:30')
            ->session('2026-12-03 07:00')
            ->build();

        $won = (new MeasureRule())->evaluate(FactsBuilder::badge(BadgeRule::MEASURE, ['measure' => 'sessions_at', 'to' => '07:00'], [2]), $facts);

        self::assertSame([], $won, '7 h pile n\'est plus « avant 7 h ».');
    }

    public function testADateBadgeIsJudgedOnTheRealStartAndNeverOnAnUnknownTime(): void
    {
        $badge = FactsBuilder::badge(BadgeRule::MOMENT, ['date' => '12-31', 'from' => '20:00']);

        $unknown = (new FactsBuilder())->session('2026-12-31 21:00', knownTime: false)->build();
        self::assertSame([], (new MomentRule())->evaluate($badge, $unknown));

        $early = (new FactsBuilder())->session('2026-12-31 19:59')->build();
        self::assertSame([], (new MomentRule())->evaluate($badge, $early));

        $night = (new FactsBuilder())->session('2026-12-31 23:30')->build();
        self::assertSame([1], self::levels((new MomentRule())->evaluate($badge, $night)));
    }

    public function testAMomentWithActivitiesNeedsTheRightSportAndDistance(): void
    {
        $badge = FactsBuilder::badge(BadgeRule::MOMENT, ['date' => '03-14', 'activities' => ['running'], 'minDistanceM' => 3140]);

        $facts = (new FactsBuilder())
            ->session('2027-03-14 10:00')
            ->activity('2027-03-14 08:00', ActivityType::CYCLING, 20000)
            ->activity('2027-03-14 09:00', ActivityType::RUNNING, 3000)
            ->build();
        self::assertSame([], (new MomentRule())->evaluate($badge, $facts));

        $facts = (new FactsBuilder())->activity('2027-03-14 09:00', ActivityType::RUNNING, 3200)->build();
        self::assertSame([1], self::levels((new MomentRule())->evaluate($badge, $facts)));
    }

    public function testTheBirthdayBadgeNeedsABirthDate(): void
    {
        $badge = FactsBuilder::badge(BadgeRule::MOMENT, ['day' => 'birthday']);

        self::assertSame([], (new MomentRule())->evaluate($badge, (new FactsBuilder())->session('2027-04-10 18:00')->build()));

        $user = (new User())->setBirthDate(new \DateTimeImmutable('1990-04-10'));
        self::assertSame([1], self::levels((new MomentRule())->evaluate($badge, (new FactsBuilder($user))->session('2027-04-10 18:00')->build())));
    }

    public function testSpecialDays(): void
    {
        self::assertTrue(SpecialDays::isEaster(FactsBuilder::at('2027-03-28')));
        self::assertFalse(SpecialDays::isEaster(FactsBuilder::at('2027-04-04')));
        self::assertTrue(SpecialDays::matches('friday_13', FactsBuilder::at('2027-08-13')));
        self::assertTrue(SpecialDays::matches('first_wednesday_june', FactsBuilder::at('2027-06-02')));
        self::assertFalse(SpecialDays::matches('first_wednesday_june', FactsBuilder::at('2027-06-09')));
        self::assertTrue(SpecialDays::isFullMoonNight(FactsBuilder::at('2025-12-04 21:00')));
        self::assertFalse(SpecialDays::isFullMoonNight(FactsBuilder::at('2025-12-19 21:00')), 'Nouvelle lune.');
        self::assertTrue(SpecialDays::isPalindromeTime(FactsBuilder::at('2027-01-01 12:21')));
        self::assertFalse(SpecialDays::isPalindromeTime(FactsBuilder::at('2027-01-01 12:22')));
    }

    public function testATimeWindowCanWrapAroundMidnight(): void
    {
        self::assertTrue(TimeWindow::contains(FactsBuilder::at('2027-01-01 23:00'), '22:00', '02:00'));
        self::assertTrue(TimeWindow::contains(FactsBuilder::at('2027-01-01 01:59'), '22:00', '02:00'));
        self::assertFalse(TimeWindow::contains(FactsBuilder::at('2027-01-01 02:00'), '22:00', '02:00'));
    }

    public function testTheVeryFirstSetOfAnExerciseIsNotARecord(): void
    {
        $badge = FactsBuilder::badge(BadgeRule::RECORD, ['minExercises' => 1]);

        $first = (new FactsBuilder())->session('2026-12-02 18:00', [FactsBuilder::set(1, reps: 5, kg: 100)])->build();
        self::assertSame([], (new RecordRule())->evaluate($badge, $first));

        $beaten = (new FactsBuilder())
            ->session('2026-12-02 18:00', [FactsBuilder::set(1, reps: 5, kg: 100)])
            ->session('2026-12-09 18:00', [FactsBuilder::set(1, reps: 5, kg: 102.5)])
            ->build();
        $won = (new RecordRule())->evaluate($badge, $beaten);
        self::assertSame('2026-12-09', $won[0]->at->format('Y-m-d'));
    }

    public function testAValueFromBeforeTheLaunchIsAValueToBeat(): void
    {
        $badge = FactsBuilder::badge(BadgeRule::RECORD, ['minExercises' => 1]);

        $facts = (new FactsBuilder())
            ->priorBest(1, load: 120)
            ->session('2026-12-02 18:00', [FactsBuilder::set(1, reps: 5, kg: 110)])
            ->build();

        self::assertSame([], (new RecordRule())->evaluate($badge, $facts));
    }

    public function testAHatTrickNeedsThreeDifferentExercises(): void
    {
        $badge = FactsBuilder::badge(BadgeRule::RECORD, ['minExercises' => 3]);

        $facts = (new FactsBuilder())
            ->priorBest(1, load: 100)->priorBest(2, reps: 10)->priorBest(3, hold: 60)
            ->session('2026-12-02 18:00', [
                FactsBuilder::set(1, reps: 1, kg: 105),
                FactsBuilder::set(1, reps: 1, kg: 110),
                FactsBuilder::set(2, reps: 12),
            ])
            ->session('2026-12-09 18:00', [
                FactsBuilder::set(1, reps: 1, kg: 112),
                FactsBuilder::set(2, reps: 13),
                FactsBuilder::set(3, reps: null, seconds: 75),
            ])
            ->build();

        $won = (new RecordRule())->evaluate($badge, $facts);
        self::assertSame('2026-12-09', $won[0]->at->format('Y-m-d'));
    }

    public function testASetThresholdAgainstBodyweightNeedsAWeightOnTheProfile(): void
    {
        $badge = FactsBuilder::badge(BadgeRule::SET, ['refKeys' => ['developpe-couche'], 'minBodyweightRatio' => 1]);
        $session = [FactsBuilder::set(1, 'developpe-couche', reps: 1, kg: 80)];

        self::assertSame([], (new SetRule())->evaluate($badge, (new FactsBuilder())->session('2026-12-02 18:00', $session)->build()));

        $user = (new User())->setWeightKg(80.0);
        self::assertSame([1], self::levels((new SetRule())->evaluate($badge, (new FactsBuilder($user))->session('2026-12-02 18:00', $session)->build())));
    }

    public function testRelativeStrengthAndSumOfBests(): void
    {
        $user = (new User())->setWeightKg(80.0);
        $facts = (new FactsBuilder($user))
            ->session('2026-12-02 18:00', [FactsBuilder::set(1, 'barbell-squat', reps: 3, kg: 100), FactsBuilder::set(2, 'developpe-couche', reps: 3, kg: 90)])
            ->session('2026-12-09 18:00', [FactsBuilder::set(3, 'souleve-de-terre-traditionnel', reps: 1, kg: 160), FactsBuilder::set(1, 'barbell-squat', reps: 1, kg: 120)])
            ->build();

        $strength = (new PeakRule())->evaluate(FactsBuilder::badge(BadgeRule::PEAK, ['measure' => 'relative_strength', 'refKeys' => ['barbell-squat']], [1, 1.25, 1.5]), $facts);
        self::assertSame([1, 2, 3], self::levels($strength));
        self::assertSame('2026-12-02', $strength[0]->at->format('Y-m-d'));
        self::assertSame('2026-12-09', $strength[2]->at->format('Y-m-d'));

        $total = (new PeakRule())->evaluate(FactsBuilder::badge(BadgeRule::PEAK, ['measure' => 'sum_of_bests', 'groups' => [['barbell-squat'], ['developpe-couche'], ['souleve-de-terre-traditionnel']]], [370]), $facts);
        self::assertSame([1], self::levels($total), '120 + 90 + 160 = 370, une fois les trois faits.');
    }

    public function testAWeekStreakBreaksOnAnEmptyWeek(): void
    {
        $facts = (new FactsBuilder())
            ->session('2026-12-01 18:00')
            ->session('2026-12-03 18:00')
            ->session('2026-12-08 18:00')
            ->session('2026-12-22 18:00')
            ->session('2026-12-29 18:00')
            ->build();

        $won = (new PeakRule())->evaluate(FactsBuilder::badge(BadgeRule::PEAK, ['measure' => 'week_streak'], [2, 3]), $facts);

        self::assertSame([1], self::levels($won));
        self::assertSame('2026-12-08', $won[0]->at->format('Y-m-d'));
    }

    public function testDoubleStreakAndHybrid(): void
    {
        $facts = (new FactsBuilder())
            ->session('2026-12-02 07:00', [FactsBuilder::set(1)])
            ->session('2026-12-03 07:00')
            ->session('2026-12-03 19:00')
            ->activity('2026-12-02 19:00', ActivityType::RUNNING, 5000)
            ->build();

        $double = (new SameDayRule())->evaluate(FactsBuilder::badge(BadgeRule::SAME_DAY, ['sessions' => 2]), $facts);
        self::assertSame('2026-12-03 19:00', $double[0]->at->format('Y-m-d H:i'));

        $hybrid = (new SameDayRule())->evaluate(FactsBuilder::badge(BadgeRule::SAME_DAY, ['strength' => 1, 'activities' => ['running']]), $facts);
        self::assertSame('2026-12-02 19:00', $hybrid[0]->at->format('Y-m-d H:i'));

        $streak = (new StreakDaysRule())->evaluate(FactsBuilder::badge(BadgeRule::STREAK_DAYS, ['days' => 2]), $facts);
        self::assertSame('2026-12-03', $streak[0]->at->format('Y-m-d'));
    }

    public function testTheWholeBodyInOneWeek(): void
    {
        $areas = array_map(static fn (TargetArea $a): string => $a->value, TargetArea::cases());
        $half = (int) (\count($areas) / 2);

        $facts = (new FactsBuilder())
            ->session('2026-12-07 18:00', [FactsBuilder::set(1, areas: \array_slice($areas, 0, $half))])
            ->session('2026-12-14 18:00', [FactsBuilder::set(2, areas: \array_slice($areas, $half))])
            ->session('2026-12-15 18:00', [FactsBuilder::set(1, areas: \array_slice($areas, 0, $half))])
            ->build();

        $won = (new WeekCoverageRule())->evaluate(FactsBuilder::badge(BadgeRule::WEEK_COVERAGE, ['of' => 'areas']), $facts);

        self::assertSame('2026-12-15', $won[0]->at->format('Y-m-d'));
    }

    public function testAComebackNeedsASessionBeforeThePause(): void
    {
        $badge = FactsBuilder::badge(BadgeRule::COMEBACK, ['days' => 30]);

        $first = (new FactsBuilder())->session('2026-12-02 18:00')->build();
        self::assertSame([], (new ComebackRule())->evaluate($badge, $first));

        $back = (new FactsBuilder())->lastBefore('2026-10-15 18:00')->session('2026-12-02 18:00')->build();
        self::assertSame([1], self::levels((new ComebackRule())->evaluate($badge, $back)));
    }

    public function testSessionConditions(): void
    {
        $facts = (new FactsBuilder())
            ->session('2026-12-02 18:00', [FactsBuilder::set(1, reps: 10, kg: 100)], live: 42 * 60 + 59, feeling: 4)
            ->build();

        self::assertSame([1], self::levels((new SessionRule())->evaluate(FactsBuilder::badge(BadgeRule::SESSION, ['liveMinutes' => 42]), $facts)));
        self::assertSame([1], self::levels((new SessionRule())->evaluate(FactsBuilder::badge(BadgeRule::SESSION, ['tonnageMultipleKg' => 1000]), $facts)));
        self::assertSame([], (new SessionRule())->evaluate(FactsBuilder::badge(BadgeRule::SESSION, ['feeling' => 5]), $facts));
    }

    public function testTheSameWorkoutTenTimesInARow(): void
    {
        $builder = new FactsBuilder();
        for ($day = 1; $day <= 9; ++$day) {
            $builder->session(sprintf('2026-12-%02d 18:00', $day), root: 7);
        }
        $builder->session('2026-12-10 18:00', root: 8)->session('2026-12-11 18:00', root: 7);

        $badge = FactsBuilder::badge(BadgeRule::REPEAT_WORKOUT, ['times' => 10]);
        self::assertSame([], (new RepeatWorkoutRule())->evaluate($badge, $builder->build()), 'Une autre séance au milieu casse la série.');

        $builder = new FactsBuilder();
        for ($day = 1; $day <= 10; ++$day) {
            $builder->session(sprintf('2026-12-%02d 18:00', $day), root: 7);
        }
        self::assertSame('2026-12-10', (new RepeatWorkoutRule())->evaluate($badge, $builder->build())[0]->at->format('Y-m-d'));
    }

    public function testTheLuckyDrawIsDeterministicAndNeedsASalt(): void
    {
        self::assertSame(LuckyRule::draw('abc', 'salt'), LuckyRule::draw('abc', 'salt'));
        self::assertNotSame(LuckyRule::draw('abc', 'salt'), LuckyRule::draw('abc', 'other'));

        $facts = (new FactsBuilder())->session('2026-12-02 18:00')->build();
        $badge = FactsBuilder::badge(BadgeRule::LUCKY, ['odds' => 1]);

        self::assertSame([1], self::levels((new LuckyRule('salt'))->evaluate($badge, $facts)), 'Une chance sur 1 : toujours gagné.');
        self::assertSame([], (new LuckyRule(''))->evaluate($badge, $facts), 'Sans sel, personne ne gagne.');
    }

    /**
     * @param list<Achievement> $achievements
     *
     * @return list<int>
     */
    private static function levels(array $achievements): array
    {
        return array_map(static fn (Achievement $a): int => $a->level, $achievements);
    }
}
