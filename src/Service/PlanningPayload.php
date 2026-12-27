<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Exercise;
use App\Entity\Goal;
use App\Entity\PlanItem;
use App\Entity\PlanTemplate;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\TargetArea;
use App\Repository\ExerciseRepository;
use App\Repository\GoalRepository;
use App\Repository\LoggedExerciseRepository;
use App\Repository\PlanTemplateRepository;
use App\Repository\ScheduledWorkoutRepository;
use App\Repository\WorkoutRepository;
use App\Service\Planning\PlanDocument;
use App\Service\Planning\Revision;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Ce qu'il faut pour composer un plan hors réseau, en une réponse : les
 * exercices et ce qui en a déjà été fait, les séances, la version de chaque plan.
 *
 * À côté du bootstrap et non dedans : celui-ci sert Kadens Live, qui consigne la
 * muscu du jour, et son client est figé.
 *
 * Un coach demande le passé d'un de ses athlètes avec `$subject` : les dernières
 * charges, les habitudes et les zones sont alors celles de l'athlète.
 *
 * @phpstan-import-type SessionDocument from PlanDocument
 */
final class PlanningPayload
{
    public function __construct(
        private readonly LibraryOwners $owners,
        private readonly CoachedLibrary $coached,
        private readonly ExerciseRepository $exercises,
        private readonly LoggedExerciseRepository $loggedExercises,
        private readonly PerformanceHistory $history,
        private readonly WorkoutRepository $workouts,
        private readonly PlanTemplateRepository $plans,
        private readonly ScheduledWorkoutRepository $scheduled,
        private readonly GoalRepository $goals,
        private readonly OffProgramRecap $offProgram,
        private readonly HeartRateZones $zones,
        private readonly ExerciseImageUrls $images,
        private readonly PlanDocument $documents,
        private readonly UrlGeneratorInterface $urls,
        private readonly Security $security,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(User $user, ?User $subject = null): array
    {
        $subject ??= $user;
        $extras = $this->offProgram->extrasByLineage($subject);
        $library = $this->workouts->findLibraryForOwnersWithContent($this->coached->ownersFor($user));
        $planOnly = $this->planOnly($subject, $library);
        $this->workouts->loadDetailedSets([...$library, ...$planOnly]);

        return [
            'exerciseLanguage' => $user->getExerciseLanguage()->value,
            'bodySilhouette' => $user->getBodySilhouette()->value,
            'exercises' => $this->exercisePayloads($user, $subject),
            'sessions' => $this->sessionPayloads($library, $user, $extras),
            'planSessions' => $this->sessionPayloads($planOnly, $user, $extras),
            'plans' => $this->planRefs($user),
            'goals' => array_map(static fn (Goal $goal): array => [
                'id' => (int) $goal->getId(),
                'title' => (string) $goal->getTitle(),
                'date' => $goal->getTargetDate()?->format('Y-m-d') ?? '',
            ], $this->goals->findUpcomingForOwner($subject)),
            'athletes' => array_map(static fn (User $athlete): array => [
                'id' => (int) $athlete->getId(),
                'name' => $athlete->getDisplayName(),
            ], $this->coached->athletesOf($user)),
            'heartRateZones' => array_map(static fn (array $zone): array => [
                'zone' => (int) substr($zone['zone']->value, 1),
                'min' => $zone['min'],
                'max' => $zone['max'],
            ], $this->zones->forUser($subject)),
            'feedUrl' => $this->feedUrl($user),
        ];
    }

    public function feedUrl(User $user): ?string
    {
        $token = $user->getCalendarFeedToken();

        return null === $token ? null : $this->urls->generate('app_calendar_feed', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exercisePayloads(User $user, User $subject): array
    {
        $library = array_values($this->exercises->findLibraryForUsers($this->owners->for($user)));
        $usage = $this->loggedExercises->usageForOwner($subject);
        $past = $this->history->bulkForIds($subject, array_map(static fn (Exercise $exercise): int => (int) $exercise->getId(), $library));
        $admin = $this->security->isGranted('ROLE_ADMIN');

        $payloads = [];
        foreach ($library as $exercise) {
            $id = (int) $exercise->getId();
            $performance = PerformanceHistoryPayload::entry($id, $past[$id]['last'] ?? null, $past[$id]['best'] ?? null, $past[$id]['bestReps'] ?? null);

            $payloads[] = [
                'id' => $id,
                'key' => $exercise->getKey(),
                'name' => $exercise->getName(),
                'nameEn' => $exercise->getNameEn(),
                'activity' => $exercise->getActivity()?->value,
                'targetAreas' => self::areas($exercise->getTargetAreas() ?? []),
                'primaryAreas' => self::areas($exercise->getPrimaryAreas()),
                'description' => $exercise->getDescription(),
                'videoUrl' => $exercise->getMediaUrl(),
                'imageUrl' => [] === $exercise->getImages() ? null : $this->images->signed($exercise)[0],
                'timesDone' => $usage[$id]['count'] ?? 0,
                'last' => $performance['last'],
                'best' => $performance['best'],
                'bestReps' => $performance['bestReps'],
                // Un exercice importé se corrige dans son fichier : l'import
                // écraserait ce qu'on y changerait ici.
                'mine' => $exercise->getOwner() === $user || (null === $exercise->getOwner() && null === $exercise->getRefKey() && $admin),
            ];
        }

        return $payloads;
    }

    /**
     * @param array<TargetArea> $areas
     *
     * @return list<string>
     */
    private static function areas(array $areas): array
    {
        return array_values(array_map(static fn (TargetArea $area): string => $area->value, $areas));
    }

    /**
     * Les plus souvent faites d'abord, puis par titre.
     *
     * @param list<Workout>                                $workouts
     * @param array<int, list<\App\Entity\LoggedExercise>> $extras
     *
     * @return list<array<string, mixed>>
     */
    private function sessionPayloads(array $workouts, User $viewer, array $extras): array
    {
        $done = [];
        $payloads = [];
        foreach ($workouts as $workout) {
            $owner = $workout->getOwner() ?? $viewer;
            $counts = $done[(int) $owner->getId()] ??= $this->timesDone($owner);

            $offProgram = [];
            foreach ($extras[(int) ($workout->getOrigin() ?? $workout)->getId()] ?? [] as $logged) {
                $key = $logged->getExercise()?->getKey();
                $set = PlanDocument::usualSet($logged);
                if (null !== $key && null !== $set) {
                    $offProgram[] = ['exercise' => $key, ...$set];
                }
            }

            $payloads[] = [
                ...$this->documents->saved($workout, $viewer),
                'timesDone' => $counts[self::titleKey((string) $workout->getTitle())] ?? 0,
                'offProgram' => $offProgram,
            ];
        }

        usort($payloads, static fn (array $a, array $b): int => [$b['timesDone'], $a['session']['title']] <=> [$a['timesDone'], $b['session']['title']]);

        return $payloads;
    }

    /**
     * Compté par titre : chaque case d'un plan porte sa propre copie.
     *
     * @return array<string, int>
     */
    private function timesDone(User $owner): array
    {
        $done = [];
        foreach ($this->workouts->countDoneByTitle($owner) as $title => $count) {
            $key = self::titleKey((string) $title);
            $done[$key] = ($done[$key] ?? 0) + $count;
        }

        return $done;
    }

    /**
     * Les séances qui ne vivent que dans un plan.
     *
     * La même sortie posée vingt-six fois fait vingt-six `Workout`. On en garde une
     * par titre, la dernière créée, si la bibliothèque n'a pas déjà ce titre.
     *
     * @param list<Workout> $library
     *
     * @return list<Workout>
     */
    private function planOnly(User $subject, array $library): array
    {
        $seen = [];
        foreach ($library as $workout) {
            if ($workout->getOwner() === $subject) {
                $seen[self::titleKey((string) $workout->getTitle())] = true;
            }
        }

        $ids = [];
        foreach ($this->workouts->planLocalTitles($subject) as $id => $title) {
            $key = self::titleKey($title);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $ids[] = $id;
            }
        }

        return $this->workouts->findWithContent($ids);
    }

    private static function titleKey(string $title): string
    {
        return mb_strtolower(trim($title));
    }

    /**
     * La version de chaque plan, dans l'ordre de création : le téléphone ne relit
     * que ceux qui ont changé.
     *
     * @return list<array{id: string, name: string, revision: string, calendarStamp: string, athlete: int|null}>
     */
    private function planRefs(User $user): array
    {
        $plans = $this->plans->findForOwnersWithContent($this->coached->ownersFor($user));
        usort($plans, static fn (PlanTemplate $a, PlanTemplate $b): int => $a->getId() <=> $b->getId());

        $cells = [];
        foreach ($plans as $plan) {
            array_push($cells, ...array_filter($plan->getPlanItems()->map(static fn (PlanItem $item): ?Workout => $item->getWorkout())->toArray()));
        }
        $this->workouts->loadDetailedSets($cells);
        $this->plans->loadGoals($plans);
        $stamps = $this->scheduled->calendarStamps($plans);

        return array_map(fn (PlanTemplate $plan): array => [
            'id' => $plan->getUuid()->toRfc4122(),
            'name' => (string) $plan->getTitle(),
            'revision' => Revision::of($this->documents->content($plan, $user)),
            'calendarStamp' => $stamps[(int) $plan->getId()] ?? '',
            'athlete' => PlanDocument::athleteId($plan->getOwner(), $user),
        ], $plans);
    }
}
