<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\Goal;
use App\Entity\ImportedActivity;
use App\Entity\LoggedSet;
use App\Entity\PageVisit;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\GoalOutcome;
use App\Enum\ScheduledStatus;
use App\Enum\SetType;
use App\Enum\TargetArea;
use App\Repository\ScheduledWorkoutRepository;
use App\Service\Badge\Fact\ActivityFact;
use App\Service\Badge\Fact\BadgeFacts;
use App\Service\Badge\Fact\SessionFact;
use App\Service\Badge\Fact\SetFact;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Charge ce que les règles de badges savent d'une personne (#145).
 *
 * Tout le réalisé depuis le lancement est hydraté, et c'est un choix : sans
 * rétroactivité, la fenêtre part de zéro et reste petite (une séance par jour
 * pendant un an, c'est 365 séances). Le jour où elle pèserait, la parade est de
 * borner chaque règle, pas de dupliquer ses calculs en SQL. Avant le lancement,
 * seuls deux repères sont lus, en agrégat : meilleures valeurs par exercice et
 * dernière séance.
 */
final class BadgeFactsLoader
{
    /** Marge de lecture avant le lancement : une séance prévue le 30 peut être faite le 2. */
    private const string WINDOW_MARGIN = '-7 days';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ScheduledWorkoutRepository $scheduled,
        private readonly BadgeClock $clock,
    ) {
    }

    public function load(User $user): ?BadgeFacts
    {
        $launch = $this->clock->launch();

        if (null === $launch) {
            return null;
        }

        $windowStart = $launch->modify(self::WINDOW_MARGIN);
        $activitiesBySession = $this->attachedActivities($user, $windowStart);
        $rows = $this->doneSessions($user, $windowStart);
        $ratings = $this->scheduled->ratingsFor(array_map(static fn (ScheduledWorkout $s): int => (int) $s->getId(), $rows));

        $priorBests = $this->priorBests($user, $windowStart);
        $lastBefore = $this->lastSessionBefore($user, $windowStart);

        $sessions = [];
        $qualifyingIds = [];
        foreach ($rows as $row) {
            $attached = $activitiesBySession[(int) $row->getId()] ?? [];
            $moment = $this->momentOf($row, $attached);
            $at = $moment ?? $this->clock->noonOf($row->getScheduledDate());

            if ($at < $launch) {
                // D'avant le lancement : un repère, jamais un gain.
                $this->foldIntoPriorBests($priorBests, $row);
                $lastBefore = null === $lastBefore || $at > $lastBefore ? $at : $lastBefore;

                continue;
            }

            if (!QualifyingSession::qualifies($row, array_map(static fn (ImportedActivity $a): ?int => $a->getMovingSeconds(), $attached))) {
                continue;
            }

            $qualifyingIds[(int) $row->getId()] = $at;
            $sessions[] = new SessionFact(
                id: (int) $row->getId(),
                uuid: $row->getUuid()->toRfc4122(),
                moment: $moment,
                at: $at,
                liveSeconds: LiveDuration::of($row),
                feeling: $ratings[(int) $row->getId()]->feeling ?? null,
                workoutRootId: $this->rootOf($row->getWorkout()),
                copiedFromDay: $this->copiedFromDay($row->getWorkout()),
                sets: $this->trainingSets($row),
                activityIds: array_map(static fn (ImportedActivity $a): int => (int) $a->getId(), $attached),
            );
        }

        usort($sessions, static fn (SessionFact $a, SessionFact $b): int => [$a->at, $a->id] <=> [$b->at, $b->id]);

        return new BadgeFacts(
            user: $user,
            launch: $launch,
            now: $this->clock->now(),
            sessions: $sessions,
            activities: $this->activities($user, $launch),
            priorBests: $priorBests,
            lastSessionBeforeLaunch: $lastBefore,
            heldPlanWeeks: $this->heldPlanWeeks($user, $launch, $qualifyingIds),
            achievedGoals: $this->achievedGoals($user, $launch),
            copiesByFriends: $this->copiesByFriends($user, $launch),
            visits: $this->visits($user, $launch),
        );
    }

    /** @return list<ScheduledWorkout> */
    private function doneSessions(User $user, \DateTimeImmutable $from): array
    {
        /** @var list<ScheduledWorkout> */
        return $this->em->createQueryBuilder()
            ->select('s', 'le', 'ls', 'e', 'w')
            ->from(ScheduledWorkout::class, 's')
            ->leftJoin('s.loggedExercises', 'le')
            ->leftJoin('le.loggedSets', 'ls')
            ->leftJoin('le.exercise', 'e')
            ->leftJoin('s.workout', 'w')
            ->andWhere('s.owner = :user')
            ->andWhere('s.status = :done')
            ->andWhere('s.scheduledDate >= :from')
            ->setParameter('user', $user)
            ->setParameter('done', ScheduledStatus::DONE)
            ->setParameter('from', $from->format('Y-m-d'))
            ->getQuery()
            ->getResult();
    }

    /** @return array<int, list<ImportedActivity>> sorties rattachées, par séance */
    private function attachedActivities(User $user, \DateTimeImmutable $from): array
    {
        /** @var list<ImportedActivity> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('a', 's')
            ->from(ImportedActivity::class, 'a')
            ->join('a.scheduledWorkout', 's')
            ->andWhere('a.owner = :user')
            ->andWhere('s.scheduledDate >= :from')
            ->setParameter('user', $user)
            ->setParameter('from', $from->format('Y-m-d'))
            ->getQuery()
            ->getResult();

        $bySession = [];
        foreach ($rows as $activity) {
            $bySession[(int) $activity->getScheduledWorkout()?->getId()][] = $activity;
        }

        return $bySession;
    }

    /** @return list<ActivityFact> */
    private function activities(User $user, \DateTimeImmutable $launch): array
    {
        /** @var list<ImportedActivity> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('a')
            ->from(ImportedActivity::class, 'a')
            ->andWhere('a.owner = :user')
            ->andWhere('a.startedAt >= :launch')
            ->setParameter('user', $user)
            ->setParameter('launch', $launch->setTimezone(new \DateTimeZone('UTC')))
            ->orderBy('a.startedAt', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(fn (ImportedActivity $a): ActivityFact => new ActivityFact(
            id: (int) $a->getId(),
            type: $a->getActivity(),
            moment: $this->clock->local($a->getStartedAt()),
            distanceMeters: $a->getDistanceMeters(),
            movingSeconds: $a->getMovingSeconds(),
            elevationMeters: $a->getElevationGainMeters(),
        ), $rows);
    }

    /**
     * Le début réel de la séance : `startedAt`, sinon sa première série datée,
     * sinon le départ d'une sortie rattachée.
     *
     * @param list<ImportedActivity> $attached
     */
    private function momentOf(ScheduledWorkout $session, array $attached): ?\DateTimeImmutable
    {
        $first = null;
        foreach ($session->getLoggedExercises() as $exercise) {
            foreach ($exercise->getLoggedSets() as $set) {
                $done = $set->getCompletedAt();
                if (null !== $done && (null === $first || $done < $first)) {
                    $first = $done;
                }
            }
        }

        $moment = $session->getStartedAt() ?? $first;

        if (null === $moment) {
            foreach ($attached as $activity) {
                $moment = null === $moment || $activity->getStartedAt() < $moment ? $activity->getStartedAt() : $moment;
            }
        }

        return null === $moment ? null : $this->clock->local($moment);
    }

    /** @return list<SetFact> */
    private function trainingSets(ScheduledWorkout $session): array
    {
        $sets = [];
        foreach ($session->getLoggedExercises() as $logged) {
            if ($logged->isSkipped() || !$logged->isTraining()) {
                continue;
            }

            $exercise = $logged->getExercise();
            $areas = array_values(array_map(static fn (TargetArea $a): string => $a->value, $exercise?->getTargetAreas() ?? []));

            foreach ($logged->getLoggedSets() as $set) {
                if (!$set->countsAsWorking()) {
                    continue;
                }
                $sets[] = new SetFact(
                    exerciseId: $exercise?->getId(),
                    refKey: $exercise?->getRefKey(),
                    reps: $set->getReps(),
                    weightKg: $set->getWeightKg(),
                    durationSeconds: $set->getDurationSeconds(),
                    areas: $areas,
                );
            }
        }

        return $sets;
    }

    private function rootOf(?Workout $workout): ?int
    {
        if (null === $workout) {
            return null;
        }

        return $workout->getOrigin()?->getId() ?? $workout->getId();
    }

    private function copiedFromDay(?Workout $workout): ?string
    {
        $source = $workout?->getCopiedFromSession();

        if (null === $source) {
            return null;
        }

        $moment = $source->getStartedAt();

        return null === $moment
            ? $source->getScheduledDate()->format('Y-m-d')
            : $this->clock->local($moment)->format('Y-m-d');
    }

    /**
     * Meilleures valeurs par exercice avant la fenêtre lue : la base de
     * comparaison des records. Toutes parties de séance confondues : un record
     * fait à l'échauffement reste une valeur à battre.
     *
     * @return array<int, array{load: float, reps: int, hold: int}>
     */
    private function priorBests(User $user, \DateTimeImmutable $before): array
    {
        $working = array_values(array_filter(SetType::cases(), static fn (SetType $t): bool => $t->countsAsWorking()));

        /** @var list<array{ex: int|string|null, load: float|string|null, reps: int|string|null, hold: int|string|null}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(le.exercise) AS ex')
            ->addSelect('MAX(CASE WHEN COALESCE(ls.reps, 0) > 0 THEN ls.weightKg ELSE 0 END) AS load')
            ->addSelect('MAX(CASE WHEN COALESCE(ls.weightKg, 0) = 0 THEN ls.reps ELSE 0 END) AS reps')
            ->addSelect('MAX(ls.durationSeconds) AS hold')
            ->from(LoggedSet::class, 'ls')
            ->join('ls.loggedExercise', 'le')
            ->join('le.scheduledWorkout', 's')
            ->andWhere('s.owner = :user')
            ->andWhere('s.status = :done')
            ->andWhere('s.scheduledDate < :before')
            ->andWhere('le.skipped = false')
            ->andWhere('le.exercise IS NOT NULL')
            ->andWhere('ls.setType IN (:working)')
            ->andWhere('(COALESCE(ls.reps, 0) > 0 OR COALESCE(ls.durationSeconds, 0) > 0)')
            ->setParameter('user', $user)
            ->setParameter('done', ScheduledStatus::DONE)
            ->setParameter('before', $before->format('Y-m-d'))
            ->setParameter('working', $working)
            ->groupBy('le.exercise')
            ->getQuery()
            ->getArrayResult();

        $bests = [];
        foreach ($rows as $row) {
            $bests[(int) $row['ex']] = [
                'load' => (float) ($row['load'] ?? 0),
                'reps' => (int) ($row['reps'] ?? 0),
                'hold' => (int) ($row['hold'] ?? 0),
            ];
        }

        return $bests;
    }

    /** @param array<int, array{load: float, reps: int, hold: int}> $bests */
    private function foldIntoPriorBests(array &$bests, ScheduledWorkout $session): void
    {
        foreach ($session->getLoggedExercises() as $logged) {
            $id = $logged->getExercise()?->getId();
            if (null === $id || $logged->isSkipped()) {
                continue;
            }
            foreach ($logged->getLoggedSets() as $set) {
                if (!$set->countsAsWorking()) {
                    continue;
                }
                $best = $bests[$id] ?? ['load' => 0.0, 'reps' => 0, 'hold' => 0];
                if (($set->getReps() ?? 0) > 0) {
                    $best['load'] = max($best['load'], (float) ($set->getWeightKg() ?? 0));
                }
                if (0.0 === (float) ($set->getWeightKg() ?? 0)) {
                    $best['reps'] = max($best['reps'], $set->getReps() ?? 0);
                }
                $best['hold'] = max($best['hold'], $set->getDurationSeconds() ?? 0);
                $bests[$id] = $best;
            }
        }
    }

    private function lastSessionBefore(User $user, \DateTimeImmutable $before): ?\DateTimeImmutable
    {
        $last = $this->em->createQueryBuilder()
            ->select('MAX(s.scheduledDate)')
            ->from(ScheduledWorkout::class, 's')
            ->andWhere('s.owner = :user')
            ->andWhere('s.status = :done')
            ->andWhere('s.scheduledDate < :before')
            ->setParameter('user', $user)
            ->setParameter('done', ScheduledStatus::DONE)
            ->setParameter('before', $before->format('Y-m-d'))
            ->getQuery()
            ->getSingleScalarResult();

        return \is_string($last) ? $this->clock->noonOf(new \DateTimeImmutable($last)) : null;
    }

    /**
     * Les semaines de plan tenues à 100 % : semaine ISO commencée après le
     * lancement, au moins une séance issue d'un plan, et toutes faites et
     * qualifiantes. Gagnée à la dernière d'entre elles.
     *
     * @param array<int, \DateTimeImmutable> $qualifying séances qualifiantes, par id
     *
     * @return list<array{at: \DateTimeImmutable, proof: list<string>}>
     */
    private function heldPlanWeeks(User $user, \DateTimeImmutable $launch, array $qualifying): array
    {
        $monday = $launch->modify('monday this week');
        if ($monday < $launch) {
            $monday = $monday->modify('+7 days');
        }

        /** @var list<array{id: int, uuid: mixed, scheduledDate: \DateTimeImmutable}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('s.id', 's.uuid', 's.scheduledDate')
            ->from(ScheduledWorkout::class, 's')
            ->andWhere('s.owner = :user')
            ->andWhere('s.sourcePlanTemplate IS NOT NULL')
            ->andWhere('s.scheduledDate >= :monday')
            ->setParameter('user', $user)
            ->setParameter('monday', $monday->format('Y-m-d'))
            ->getQuery()
            ->getArrayResult();

        $weeks = [];
        foreach ($rows as $row) {
            $weeks[$row['scheduledDate']->format('o-W')][] = $row;
        }
        ksort($weeks);

        $held = [];
        foreach ($weeks as $week) {
            $last = null;
            $proof = [];
            foreach ($week as $row) {
                $at = $qualifying[(int) $row['id']] ?? null;
                if (null === $at) {
                    continue 2;
                }
                $last = null === $last || $at > $last ? $at : $last;
                $proof[] = (string) $row['uuid'];
            }
            // Une semaine lue a au moins une séance : `$last` est posé.
            $held[] = ['at' => $last, 'proof' => $proof];
        }

        usort($held, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $held;
    }

    /** @return list<array{at: \DateTimeImmutable, proof: string}> */
    private function achievedGoals(User $user, \DateTimeImmutable $launch): array
    {
        /** @var list<Goal> $goals */
        $goals = $this->em->getRepository(Goal::class)->findBy(['owner' => $user, 'outcome' => GoalOutcome::ACHIEVED]);

        $now = $this->clock->now();
        $achieved = [];
        foreach ($goals as $goal) {
            $target = $goal->getTargetDate();
            if (null === $target) {
                continue;
            }
            $at = $this->clock->noonOf($target);
            if ($at < $launch) {
                continue;
            }
            // Clos atteint avant l'échéance : daté de la dernière retouche de
            // l'objectif (le moment où on l'a clos), jamais dans le futur. Pas
            // « maintenant » : la date bougerait à chaque recalcul.
            if ($at > $now) {
                $touched = $goal->getUpdatedAt() ?? $goal->getCreatedAt();
                $at = null === $touched ? $now : min($now, $this->clock->local($touched));
            }
            $achieved[] = ['at' => $at, 'proof' => 'goal:'.$goal->getId()];
        }

        usort($achieved, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $achieved;
    }

    /** @return list<array{at: \DateTimeImmutable, proof: string}> */
    private function copiesByFriends(User $user, \DateTimeImmutable $launch): array
    {
        /** @var list<Workout> $copies */
        $copies = $this->em->createQueryBuilder()
            ->select('w')
            ->from(Workout::class, 'w')
            ->join('w.copiedFromSession', 'cs')
            ->andWhere('cs.owner = :user')
            ->andWhere('w.owner <> :user')
            ->andWhere('w.createdAt >= :launch')
            ->setParameter('user', $user)
            ->setParameter('launch', $launch->setTimezone(new \DateTimeZone('UTC')))
            ->orderBy('w.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter(array_map(fn (Workout $w): ?array => null === $w->getCreatedAt() ? null : [
            'at' => $this->clock->local($w->getCreatedAt()),
            'proof' => 'copy:'.$w->getId(),
        ], $copies)));
    }

    /** @return list<array{page: string, at: \DateTimeImmutable, proof: string}> */
    private function visits(User $user, \DateTimeImmutable $launch): array
    {
        /** @var list<PageVisit> $visits */
        $visits = $this->em->createQueryBuilder()
            ->select('v')
            ->from(PageVisit::class, 'v')
            ->andWhere('v.user = :user')
            ->andWhere('v.visitedAt >= :launch')
            ->setParameter('user', $user)
            ->setParameter('launch', $launch->setTimezone(new \DateTimeZone('UTC')))
            ->orderBy('v.visitedAt', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(fn (PageVisit $v): array => [
            'page' => $v->getPage(),
            'at' => $this->clock->local($v->getVisitedAt()),
            'proof' => sprintf('visit:%s:%s', $v->getPage(), $v->getDay()->format('Y-m-d')),
        ], $visits);
    }
}
