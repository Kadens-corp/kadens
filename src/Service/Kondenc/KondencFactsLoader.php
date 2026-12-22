<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use App\Entity\LoggedExercise;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Enum\LogDeviation;
use App\Enum\ScheduledStatus;
use App\Repository\ExerciseRepository;
use App\Repository\LoggedSetRepository;
use App\Repository\ScheduledWorkoutRepository;
use App\Service\Badge\BadgeClock;
use App\Service\Badge\LiveDuration;
use App\Service\EnduranceStats;
use App\Service\ExerciseNaming;
use App\Service\LogComparator;
use App\Service\SessionNature;
use App\Service\SessionRecords;
use App\Service\TrainingStats;

/**
 * Lit en base ce que raconte le KondenC (#142).
 *
 * **Aucun chiffre n'a de définition ici.** Séances, tonnage, zones et sorties
 * viennent de `TrainingStats`, les records de `SessionRecords`, l'écart au
 * programme de `LogComparator`, la durée de `LiveDuration` : le KondenC ne peut
 * pas contredire `/profile/stats`.
 *
 * **Une passe hydratante, assumée** : l'écart au programme et la durée active se
 * lisent sur les entités, les réécrire en SQL les dupliquerait. Elle est bornée à
 * une année, sur une page ouverte quelques fois par an.
 *
 * @phpstan-import-type PlanTally from KondencFacts
 */
final readonly class KondencFactsLoader
{
    /**
     * Plus court, ce n'est pas une séance suivie en direct : c'est une séance
     * cochée d'un coup, dont la durée ne dit rien.
     */
    private const int MIN_LIVE_SECONDS = 600;

    public function __construct(
        private TrainingStats $stats,
        private ScheduledWorkoutRepository $scheduled,
        private LoggedSetRepository $sets,
        private ExerciseRepository $exercises,
        private ExerciseNaming $naming,
        private SessionNature $natures,
        private SessionRecords $records,
        private LogComparator $comparator,
        private BadgeClock $clock,
        private KondencBadges $badges,
    ) {
    }

    public function load(User $user, KondencEdition $edition): KondencFacts
    {
        $period = $edition->period;
        $start = $period->start ?? throw new \LogicException('Une édition du KondenC a toujours un début.');
        $stats = $this->stats->over($user, $period);
        $natures = $this->natures->dominantByScheduled($user, $start, $period->end);
        $exerciseSessions = $this->sets->exerciseSessionsForOwner($user, $start, $period->end, KondencProfiler::HEAVY_REPS);

        $exerciseIds = array_values(array_unique(array_filter(
            array_column($exerciseSessions, 'exerciseId'),
            static fn (?int $id): bool => null !== $id,
        )));
        $names = [];
        foreach ([] === $exerciseIds ? [] : $this->exercises->findBy(['id' => $exerciseIds]) as $exercise) {
            $names[(int) $exercise->getId()] = $this->naming->label($exercise);
        }

        $sports = [];
        foreach (EnduranceStats::SPORTS as $sport) {
            $meters = $stats['volume'][$sport->value]['meters'];
            if ($meters > 0) {
                $sports[] = ['activity' => $sport, 'meters' => $meters];
            }
        }
        usort($sports, static fn (array $a, array $b): int => $b['meters'] <=> $a['meters']);

        // La montre : les sorties d'endurance importées. Une séance de salle
        // qu'elle aurait aussi enregistrée est déjà dans les heures de muscu.
        $outings = $stats['endurance']['summary'];

        [$gymSeconds, $plan, $skipped] = $this->readSessions($user, $start, $period->end, $natures);

        return new KondencFacts(
            edition: $edition,
            sex: $user->getSex(),
            sessions: array_map(static fn (array $session): array => [
                'id' => $session['id'],
                'date' => $session['date'],
                'title' => $session['title'],
                'feeling' => $session['rating']->feeling,
            ], $this->scheduled->doneSessionsForOwner($user, $start, $period->end)),
            natures: $natures,
            activeDays: $stats['regularity']['activeDays'],
            bestStreak: $stats['regularity']['bestStreak'],
            bestMonth: $stats['regularity']['bestMonth'],
            unloggedStrength: $stats['unloggedStrength'],
            gymSeconds: $gymSeconds,
            watchSeconds: array_sum(array_column($outings, 'seconds')),
            tonnageKg: $stats['volume']['gym']['tonnageKg'],
            exerciseSessions: $exerciseSessions,
            exerciseNames: $names,
            setsByArea: $stats['setsByArea'],
            sports: $sports,
            elevation: array_sum(array_column(
                array_filter($outings, static fn (array $sport): bool => null !== $sport['elevationLabel']),
                'elevation',
            )),
            records: $this->records->between($user, $exerciseIds, $start, $period->end),
            plan: $plan,
            skipped: $skipped,
            badgesLaunch: $this->clock->launch(),
            badges: $this->badges->during($user, $edition->year),
        );
    }

    /**
     * @param array<int, ActivityType> $natures
     *
     * @return array{array<int, int>, PlanTally, array<string, int>} durées de salle, écart au programme, exercices sautés
     */
    private function readSessions(User $user, \DateTimeImmutable $start, \DateTimeImmutable $end, array $natures): array
    {
        $seconds = [];
        $plan = KondencFacts::NO_PLAN;
        $skipped = [];

        foreach ($this->scheduled->findWindowWithContentAndLog($user, $start, $end) as $session) {
            if (ScheduledStatus::DONE !== $session->getStatus()) {
                continue;
            }

            $id = (int) $session->getId();
            $live = ActivityType::GYM === ($natures[$id] ?? null) ? LiveDuration::of($session) : null;
            if (null !== $live && $live >= self::MIN_LIVE_SECONDS) {
                $seconds[$id] = $live;
            }

            foreach ($session->getLoggedExercises() as $logged) {
                if ($logged->isSkipped()) {
                    $name = $this->naming->label($logged->getExercise(), $logged->getExerciseName());
                    $skipped[$name] = ($skipped[$name] ?? 0) + 1;
                }
            }

            $comparison = $this->comparator->compare($session);
            // Une séance sans programme n'a rien tenu ni dépassé.
            if ([] === array_filter($comparison, static fn (array $line): bool => null !== $line['planned'])) {
                continue;
            }

            ++$plan['sessions'];
            foreach ($comparison as $line) {
                match ($line['status']) {
                    LogDeviation::HELD => ++$plan['held'],
                    LogDeviation::EXCEEDED => ++$plan['exceeded'],
                    LogDeviation::LIGHTENED => ++$plan['lightened'],
                    LogDeviation::SKIPPED, LogDeviation::NOT_LOGGED => ++$plan['skipped'],
                    LogDeviation::UNPLANNED => $plan['offProgram'] += self::wasDone($line['logged']) ? 1 : 0,
                };
            }
        }

        arsort($skipped);

        return [$seconds, $plan, $skipped];
    }

    private static function wasDone(?LoggedExercise $logged): bool
    {
        return null !== $logged && !$logged->isSkipped() && !$logged->getLoggedSets()->isEmpty();
    }
}
