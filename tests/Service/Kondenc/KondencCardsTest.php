<?php

declare(strict_types=1);

namespace App\Tests\Service\Kondenc;

use App\Entity\Badge;
use App\Enum\ActivityType;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Enum\KondencCard;
use App\Enum\KondencProfile;
use App\Enum\Sex;
use App\Service\BodyLoad;
use App\Service\Kondenc\KondencCards;
use App\Service\Kondenc\KondencEdition;
use App\Service\Kondenc\KondencEquivalences;
use App\Service\Kondenc\KondencFacts;
use App\Service\Kondenc\KondencProfiler;
use App\Service\StatsPeriod;
use PHPUnit\Framework\TestCase;

/**
 * Les cartes et le profil, sur des faits écrits à la main : ce qui se tait, ce
 * qui gagne, ce qui se compare.
 *
 * @phpstan-import-type SessionFact from KondencFacts
 * @phpstan-import-type ExerciseSession from KondencFacts
 */
final class KondencCardsTest extends TestCase
{
    public function testAYearWithoutSessionsHasNoCards(): void
    {
        self::assertSame([], $this->cards(new KondencFacts($this->edition())));
    }

    public function testARunnerNeverReadsAboutTheGym(): void
    {
        $cards = $this->cards(new KondencFacts(
            $this->edition(),
            sessions: $this->weekly(12),
            natures: array_fill(1, 12, ActivityType::RUNNING),
            sports: [['activity' => ActivityType::RUNNING, 'meters' => 120000]],
        ));

        self::assertArrayHasKey('endurance', $cards);
        self::assertSame([], array_intersect(['tonnage', 'body', 'exercise', 'feats', 'record_sessions', 'planned', 'hours'], array_keys($cards)));
    }

    public function testAFewKilometresDoNotMakeAnEnduranceCard(): void
    {
        $with = fn (int $meters): array => $this->cards(new KondencFacts(
            $this->edition(),
            sessions: $this->weekly(3),
            sports: [['activity' => ActivityType::RUNNING, 'meters' => $meters]],
        ));

        self::assertArrayNotHasKey('endurance', $with(3000));
        self::assertArrayHasKey('endurance', $with(10000));
    }

    public function testTheFavouriteExerciseIsTheOneOfMostSessions(): void
    {
        $exercise = $this->cards(new KondencFacts(
            $this->edition(),
            sessions: $this->weekly(3),
            exerciseSessions: [
                $this->row(1, 10, sets: 3, tonnage: 2000),
                $this->row(2, 10, sets: 3, tonnage: 3000),
                $this->row(3, 20, sets: 30, tonnage: 9000),
            ],
            exerciseNames: [10 => 'Squat', 20 => 'Tractions'],
        ))['exercise'];

        self::assertSame('Squat', $exercise['name']);
        self::assertSame([100, 150], $exercise['plates']);
    }

    /** Cent cases à dessiner : trois tiers arrondis en laisseraient une vide. */
    public function testPlannedSharesAlwaysFillTheHundredSquares(): void
    {
        $percents = $this->cards(new KondencFacts(
            $this->edition(),
            sessions: $this->weekly(1),
            plan: ['held' => 1, 'exceeded' => 1, 'lightened' => 1] + KondencFacts::NO_PLAN,
        ))['planned']['percents'];

        self::assertSame(100, array_sum($percents));
        self::assertSame(0, $percents['skipped']);
    }

    /** Un jour sans, au début ou à la fin, ne décide pas du progrès. */
    public function testProgressComparesTheTwoFirstAndTwoLastSessions(): void
    {
        $facts = fn (int $count): KondencFacts => new KondencFacts(
            $this->edition(),
            sessions: $this->weekly(5),
            exerciseSessions: \array_slice([
                $this->row(1, 10, e1rm: 100),
                $this->row(2, 10, e1rm: 60),
                $this->row(3, 10, e1rm: 150),
                $this->row(4, 10, e1rm: 118),
                $this->row(5, 10, e1rm: 70),
            ], 0, $count),
            exerciseNames: [10 => 'Squat'],
            records: [['scheduledId' => 3, 'date' => new \DateTimeImmutable('2026-01-19'), 'exerciseId' => 10]],
        );

        self::assertSame(['name' => 'Squat', 'percent' => 18, 'fromKg' => 100.0, 'toKg' => 118.0], $this->cards($facts(5))['feats']['progress']);
        self::assertNull($this->cards($facts(3))['feats']['progress'], 'Trois séances ne font pas une progression.');
    }

    public function testAFewRatingsDoNotMakeAYearlyMood(): void
    {
        self::assertArrayNotHasKey('feeling', $this->cards(new KondencFacts($this->edition(), sessions: $this->weekly(9, feeling: 5))));
        self::assertSame(5.0, $this->cards(new KondencFacts($this->edition(), sessions: $this->weekly(10, feeling: 5)))['feeling']['average']);
    }

    /** Ni le mois commencé en route, ni celui en cours, ne sont « creux ». */
    public function testAPartialMonthIsNeverTheHollowOne(): void
    {
        $sessions = $this->on(['2026-08-28', '2026-09-01', '2026-09-08', '2026-10-01', '2026-10-08', '2026-10-15', '2026-11-02', '2026-11-04', '2026-11-05', '2026-12-01']);
        $dark = $this->cards(new KondencFacts($this->edition(ongoing: true), sessions: $sessions))['dark_side'];

        self::assertSame(['month' => '2026-09', 'sessions' => 2], $dark['hollowMonth']);
    }

    public function testBadgesAreAnnouncedOnlyWhenTheyComeAfterTheYear(): void
    {
        $facts = fn (?string $launch): KondencFacts => new KondencFacts(
            $this->edition(),
            sessions: $this->weekly(1),
            badgesLaunch: null === $launch ? null : new \DateTimeImmutable($launch),
        );

        self::assertArrayHasKey('badges', $this->cards($facts('2027-01-01')));
        self::assertArrayNotHasKey('badges', $this->cards($facts('2026-06-01')));
        self::assertArrayNotHasKey('badges', $this->cards($facts(null)));
    }

    /** Neuf exploits récents ne cachent ni le titre, ni la médaille, ni l'événement. */
    public function testWonBadgesReplaceTheAnnouncementAndShowEveryFamily(): void
    {
        $badge = static fn (string $key, BadgeFamily $family, int $level, string $day): array => [
            'badge' => new Badge($key, $family, BadgeRule::MEASURE, $key, ''),
            'level' => $level,
            'wonAt' => new \DateTimeImmutable($day),
        ];
        $feats = array_map(static fn (int $i): array => $badge('exploit-'.$i, BadgeFamily::FEAT, 1, '2026-12-'.($i + 10)), range(1, 10));
        $cards = $this->cards(new KondencFacts(
            $this->edition(),
            sessions: $this->weekly(1),
            badgesLaunch: new \DateTimeImmutable('2026-01-01'),
            badges: [
                ...$feats,
                $badge('bronze', BadgeFamily::TIER, 1, '2026-12-20'),
                $badge('or', BadgeFamily::TIER, 3, '2026-02-01'),
                $badge('titre', BadgeFamily::TITLE, 1, '2026-01-05'),
                $badge('noel', BadgeFamily::EVENT, 1, '2026-12-25'),
            ],
        ));

        self::assertSame(14, $cards['badges']['count']);
        self::assertSame(
            ['titre', 'exploit-10', 'or', 'noel', 'exploit-9', 'bronze', 'exploit-8', 'exploit-7', 'exploit-6'],
            array_map(static fn (array $fact): string => $fact['badge']->getBadgeKey(), $cards['badges']['shown']),
        );
    }

    public function testNoProfileOnAHandfulOfSessions(): void
    {
        self::assertArrayNotHasKey('profile', $this->cards(new KondencFacts($this->edition(), sessions: $this->weekly(9))));
    }

    public function testTheMostMarkedTraitWins(): void
    {
        // 48 semaines sur 52, moitié muscu moitié course : régulier ET hybride, mais
        // l'hybride est à fond quand la régularité dépasse à peine son seuil.
        $natures = [];
        foreach (range(1, 48) as $id) {
            $natures[$id] = 0 === $id % 2 ? ActivityType::GYM : ActivityType::RUNNING;
        }
        $sessions = $this->weekly(48);

        $balanced = $this->profile(new KondencFacts($this->edition(), sessions: $sessions, natures: $natures));
        self::assertSame(KondencProfile::HYBRID, $balanced['profile']);
        self::assertGreaterThan(0, $balanced['scores']['metronome']);
        self::assertSame(1.0, $balanced['scores']['hybrid']);
    }

    /** Arriver en septembre n'est pas être irrégulier. */
    public function testRegularityCountsFromTheFirstSession(): void
    {
        $days = [];
        for ($day = new \DateTimeImmutable('2026-09-07'); $day->format('Y') < '2027'; $day = $day->modify('+7 days')) {
            $days[] = $day->format('Y-m-d');
        }

        $profile = $this->profile(new KondencFacts($this->edition(), sessions: $this->on($days)));
        self::assertSame(KondencProfile::METRONOME, $profile['profile']);
        self::assertSame('17 semaines actives sur 17', $profile['proof']);
    }

    public function testBigMonthsThenNothingIsTheSwitch(): void
    {
        $days = [];
        foreach (['01', '02', '03', '04', '05', '06'] as $month) {
            foreach (range(1, 12) as $n) {
                $days[] = \sprintf('2026-%s-%02d', $month, 2 * $n);
            }
        }

        self::assertSame(KondencProfile::SWITCH, $this->profile(new KondencFacts($this->edition(), sessions: $this->on($days)))['profile']);
    }

    public function testBodyShareNamesTheIceCreamAndTheTRex(): void
    {
        $with = fn (int $upper, int $lower): KondencProfile => $this->profile(new KondencFacts(
            $this->edition(),
            sessions: $this->monthly(),
            setsByArea: ['chest' => $upper, 'quadriceps' => $lower, 'abs' => 500],
        ))['profile'];

        self::assertSame(KondencProfile::ICE_CREAM, $with(170, 30));
        self::assertSame(KondencProfile::T_REX, $with(50, 150));
        self::assertSame(KondencProfile::SWISS_KNIFE, $with(110, 90));
    }

    public function testSessionLengthNamesTheHurriedAndTheConcierge(): void
    {
        $with = fn (int $minutes, ?Sex $sex = null): string => $this->profile(new KondencFacts(
            $this->edition(),
            sex: $sex,
            sessions: $this->monthly(),
            gymSeconds: array_fill(1, 12, $minutes * 60),
        ))['label'];

        self::assertSame('Le Pressé', $with(50));
        self::assertSame('La Pressée', $with(50, Sex::FEMALE));
        self::assertSame('Le Concierge', $with(120));
        self::assertSame('Le Couteau suisse', $with(75));
    }

    /** @return array<string, array<string, mixed>> */
    private function cards(KondencFacts $facts): array
    {
        $service = new KondencCards(
            new KondencEquivalences(\dirname(__DIR__, 3).'/data/kondenc/equivalences.json'),
            new KondencProfiler(),
            new BodyLoad(),
        );

        $cards = [];
        foreach ($service->for($facts) as $card) {
            $cards[$card['card']->value] = $card['data'];
        }

        return $cards;
    }

    /** @return array{profile: KondencProfile, label: string, proof: string, scores: array<string, float>} */
    private function profile(KondencFacts $facts): array
    {
        return (new KondencProfiler())->for($facts) ?? self::fail('Un profil était attendu.');
    }

    private function edition(bool $ongoing = false): KondencEdition
    {
        return new KondencEdition(
            2026,
            $ongoing ? StatsPeriod::yearToDate(new \DateTimeImmutable('2026-12-20')) : StatsPeriod::year(2026),
            $ongoing,
            true,
        );
    }

    /** @return list<SessionFact> une séance par mois : assez pour un profil, sans trait de rythme */
    private function monthly(): array
    {
        return $this->on(array_map(static fn (int $month): string => \sprintf('2026-%02d-05', $month), range(1, 12)));
    }

    /** @return list<SessionFact> une séance par semaine depuis le lundi 5 janvier */
    private function weekly(int $count, ?int $feeling = null): array
    {
        $first = new \DateTimeImmutable('2026-01-05');

        return $this->on(array_map(static fn (int $i): string => $first->modify('+'.($i * 7).' days')->format('Y-m-d'), range(0, $count - 1)), $feeling);
    }

    /**
     * @param list<string> $days
     *
     * @return list<SessionFact>
     */
    private function on(array $days, ?int $feeling = null): array
    {
        $sessions = [];
        foreach ($days as $i => $day) {
            $sessions[] = ['id' => $i + 1, 'date' => new \DateTimeImmutable($day), 'title' => 'Séance', 'feeling' => $feeling];
        }

        return $sessions;
    }

    /** @return ExerciseSession */
    private function row(int $session, int $exercise, int $sets = 3, float $tonnage = 0, float $e1rm = 0): array
    {
        return [
            'scheduledId' => $session,
            'date' => new \DateTimeImmutable('2026-01-05'),
            'exerciseId' => $exercise,
            'workingSets' => $sets,
            'reps' => 10 * $sets,
            'tonnageKg' => $tonnage,
            'loadedSets' => $sets,
            'heavySets' => 0,
            'e1rm' => $e1rm,
        ];
    }
}
