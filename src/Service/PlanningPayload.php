<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Block;
use App\Entity\Exercise;
use App\Entity\PrescribedExercise;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\TargetArea;
use App\Repository\ExerciseRepository;
use App\Repository\LoggedExerciseRepository;
use App\Repository\WorkoutRepository;

/**
 * Ce qu'il faut pour composer un plan hors réseau, en une réponse : les
 * exercices, ce que le lecteur en a déjà fait, et ses séances existantes.
 *
 * À côté du bootstrap et non dedans : celui-ci sert Kadens Live, qui consigne la
 * muscu du jour. Il ne descend ni la bibliothèque de séances, ni le cardio, et
 * son client est figé.
 *
 * **Le bloc-notes privé n'entre jamais ici**, ni celui de la séance ni celui du
 * plan : même garde que le reste de l'API.
 *
 * @phpstan-import-type ApiPerformance from PerformanceHistoryPayload
 *
 * @phpstan-type PlanningExercise array{id: int, key: string|null, name: string|null, nameEn: string|null, activity: string|null, targetAreas: list<string>, primaryAreas: list<string>, timesDone: int, last: ApiPerformance|null}
 * @phpstan-type PlanningStep array{exerciseId: int, type: string|null, sets: int, reps: int|null, weightKg: float|null, durationSeconds: int|null, distanceMeters: int|null, paceSecondsPerKm: int|null, intensityZone: string|null}
 * @phpstan-type PlanningBlock array{role: string|null, rounds: int, steps: list<PlanningStep>}
 * @phpstan-type PlanningWorkout array{id: int, title: string|null, inLibrary: bool, timesDone: int, blocks: list<PlanningBlock>}
 * @phpstan-type Planning array{exerciseLanguage: string, bodySilhouette: string, exercises: list<PlanningExercise>, workouts: list<PlanningWorkout>}
 */
final class PlanningPayload
{
    public function __construct(
        private readonly LibraryOwners $owners,
        private readonly ExerciseRepository $exercises,
        private readonly LoggedExerciseRepository $loggedExercises,
        private readonly PerformanceHistory $history,
        private readonly WorkoutRepository $workouts,
    ) {
    }

    /**
     * @return Planning
     */
    public function build(User $user): array
    {
        return [
            'exerciseLanguage' => $user->getExerciseLanguage()->value,
            'bodySilhouette' => $user->getBodySilhouette()->value,
            'exercises' => $this->exercisePayloads($user),
            'workouts' => $this->workoutPayloads($user),
        ];
    }

    /**
     * @return list<PlanningExercise>
     */
    private function exercisePayloads(User $user): array
    {
        $library = $this->exercises->findLibraryForUsers($this->owners->for($user));
        $usage = $this->loggedExercises->usageForOwner($user);
        $last = $this->history->lastForIds($user, array_map(static fn (Exercise $exercise): int => (int) $exercise->getId(), array_values($library)));

        $payloads = [];
        foreach ($library as $exercise) {
            $id = (int) $exercise->getId();
            $past = $last[$id] ?? null;

            $payloads[] = [
                'id' => $id,
                // La clé d'import, stable d'une base à l'autre. `null` pour un
                // exercice perso.
                'key' => $exercise->getRefKey(),
                'name' => $exercise->getName(),
                'nameEn' => $exercise->getNameEn(),
                'activity' => $exercise->getActivity()?->value,
                'targetAreas' => self::areas($exercise->getTargetAreas() ?? []),
                'primaryAreas' => self::areas($exercise->getPrimaryAreas()),
                'timesDone' => $usage[$id]['count'] ?? 0,
                'last' => null === $past ? null : PerformanceHistoryPayload::entry($id, $past, null, null)['last'],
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
     * @return list<PlanningWorkout>
     */
    private function workoutPayloads(User $user): array
    {
        $done = [];
        foreach ($this->workouts->countDoneByTitle($user) as $title => $count) {
            $key = self::titleKey((string) $title);
            $done[$key] = ($done[$key] ?? 0) + $count;
        }

        $payloads = [];
        foreach ($this->pickable($user) as $workout) {
            $payloads[] = [
                'id' => (int) $workout->getId(),
                'title' => $workout->getTitle(),
                'inLibrary' => !$workout->isPlanLocal(),
                'timesDone' => $done[self::titleKey((string) $workout->getTitle())] ?? 0,
                'blocks' => array_values(array_map(self::block(...), $workout->getBlocks()->toArray())),
            ];
        }

        usort($payloads, static fn (array $a, array $b): int => [$b['timesDone'], $a['title']] <=> [$a['timesDone'], $b['title']]);

        return $payloads;
    }

    /**
     * La bibliothèque, plus les séances qui ne vivent que dans un plan.
     *
     * Une case de plan porte sa propre copie de la séance : la même sortie posée
     * vingt-six fois fait vingt-six `Workout`. On en garde une par titre, la
     * dernière créée, et seulement si la bibliothèque n'a pas déjà ce titre.
     *
     * @return list<Workout>
     */
    private function pickable(User $user): array
    {
        $library = $this->workouts->findLibraryForOwnerWithContent($user);

        $seen = [];
        foreach ($library as $workout) {
            $seen[self::titleKey((string) $workout->getTitle())] = true;
        }

        $ids = [];
        foreach ($this->workouts->planLocalTitles($user) as $id => $title) {
            $key = self::titleKey($title);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $ids[] = $id;
            }
        }

        $picked = [...$library, ...$this->workouts->findWithContent($ids)];
        $this->workouts->loadDetailedSets($picked);

        return $picked;
    }

    private static function titleKey(string $title): string
    {
        return mb_strtolower(trim($title));
    }

    /**
     * @return PlanningBlock
     */
    private static function block(Block $block): array
    {
        $steps = [];
        foreach ($block->getPrescribedExercises() as $prescribed) {
            $exercise = $prescribed->getExercise();
            if ($exercise instanceof Exercise) {
                $steps[] = self::step($prescribed, (int) $exercise->getId());
            }
        }

        return [
            'role' => $block->getRole()?->value,
            'rounds' => max(1, $block->getRounds()),
            'steps' => $steps,
        ];
    }

    /**
     * Une ligne, ramenée à un seul jeu de valeurs. En séries détaillées : le
     * nombre de séries de travail, et les répétitions de la plus lourde.
     *
     * @return PlanningStep
     */
    private static function step(PrescribedExercise $prescribed, int $exerciseId): array
    {
        $reps = $prescribed->getReps();
        $seconds = $prescribed->getDurationSeconds();

        $heaviest = null;
        foreach ($prescribed->getDetailedSets() as $set) {
            if ($set->getSetType()->countsAsWorking() && (null === $heaviest || $set->getWeightKg() > $heaviest->getWeightKg())) {
                $heaviest = $set;
            }
        }
        if (null !== $heaviest) {
            $reps = $heaviest->getReps();
            $seconds = $heaviest->getDurationSeconds();
        }

        return [
            'exerciseId' => $exerciseId,
            'type' => $prescribed->getPrescriptionType()?->value,
            'sets' => $prescribed->getWorkingSetCount(),
            'reps' => $reps,
            'weightKg' => null !== $heaviest ? $heaviest->getWeightKg() : $prescribed->getWeightKg(),
            'durationSeconds' => $seconds,
            'distanceMeters' => $prescribed->getDistanceMeters(),
            'paceSecondsPerKm' => $prescribed->getPaceSecondsPerKm(),
            'intensityZone' => $prescribed->getIntensityZone(),
        ];
    }
}
