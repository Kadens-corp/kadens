<?php

namespace App\Service;

use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\PrescribedExercise;
use App\Entity\PrescribedSet;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\PrescriptionType;
use App\Enum\SetType;
use App\Repository\ScheduledWorkoutRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Décide de quoi part une séance qu'on repose dans un plan : la seule autorité
 * sur « reprogrammer Upper A ».
 *
 * Sans réalisation dans sa lignée, la copie part de la séance de bibliothèque
 * (le fork à la pose d'avant). Avec, elle part de **la dernière séance faite** :
 * sa structure d'alors (exercices ajoutés ou retirés en cours de plan compris),
 * puis le réalisé logué reporté en prescrit, exercice par exercice. On reprend
 * donc là où on s'est arrêté, pas là où la bibliothèque s'est figée.
 *
 * Ce qui est reporté, et seulement ça :
 * - les exercices de force (`SETS_REPS` / `SETS_TIME`) non passés, rattachés à
 *   un exercice prescrit de la séance faite. Un exercice logué hors prescrit n'a
 *   pas de case où atterrir, le cardio ne se logue pas (il s'importe) ;
 * - les séries qui ont une valeur (au moins une rep ou une seconde). Une série
 *   cochée « ? » a eu lieu mais ne dit rien à reprendre. Sans aucune série
 *   chiffrée, le prescrit de la séance faite reste tel quel ;
 * - l'exercice FAIT, quand il a remplacé celui de la ligne : le leg extension
 *   prend la place du squat, avec ses séries. Les charges de l'un ne vont jamais
 *   sur l'autre ;
 * - l'échauffement est GARDÉ, contrairement au volume : il fait partie de ce
 *   qu'on refera, et il reste hors décompte de travail côté prescrit aussi.
 *
 * Forme du report : des séries de travail toutes identiques reviennent en mode
 * simple (3 × 8 à 80 kg reste lisible comme tel) ; dès que les séries diffèrent
 * ou qu'il y a un échauffement, mode détaillé, une ligne par série. Repos, RPE
 * et notes prescrits ne bougent pas : le réalisé ne les décrit pas. Sauf la note
 * d'un exercice remplacé : elle parle de l'autre.
 */
final class LineageSeed
{
    private const LOGGABLE = [PrescriptionType::SETS_REPS, PrescriptionType::SETS_TIME];

    public function __construct(
        private readonly ScheduledWorkoutRepository $scheduledRepository,
        private readonly WorkoutCloner $cloner,
        private readonly SetSynchronizer $setSynchronizer,
        private readonly WorkoutEstimator $estimator,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * La dernière séance faite de la lignée, ou null si elle n'a jamais été faite.
     */
    public function latestDone(Workout $origin): ?ScheduledWorkout
    {
        return $this->scheduledRepository->findDoneInLineage($origin, 1)[0] ?? null;
    }

    /**
     * Crée la copie locale de plan de `$origin` (persistée, pas flushée, comme
     * `WorkoutCloner`). Elle garde le titre de la bibliothèque : on repose
     * « Upper A », même si une copie a été renommée en route.
     */
    public function seed(Workout $origin, User $owner): Workout
    {
        $latest = $this->latestDone($origin);
        $base = $latest?->getWorkout();

        if (null === $latest || null === $base) {
            return $this->cloner->cloneWorkout($origin, $owner, $origin->getTitle(), true);
        }

        /** @var \SplObjectStorage<PrescribedExercise, PrescribedExercise> $map */
        $map = new \SplObjectStorage();
        $copy = $this->cloner->cloneWorkout($base, $owner, $origin->getTitle(), true, $map);

        foreach ($latest->getLoggedExercises() as $logged) {
            $source = $logged->getSourcePrescribedExercise();
            if (null !== $source && $map->offsetExists($source)) {
                $this->applyLogged($map[$source], $logged);
            }
        }

        $copy->setEstimatedDurationMinutes($this->estimator->estimateMinutes($copy));

        return $copy;
    }

    /**
     * Un exercice prescrit tiré d'un exercice fait HORS PROGRAMME, pour « Ajouter
     * à la séance » (cf. `OffProgramRecap`). Pas de case d'origine ici : on part
     * de rien, avec la même règle de report que la pose (séries chiffrées,
     * échauffement gardé, mode simple si tout est identique).
     *
     * Null si l'exercice n'existe plus en bibliothèque : il n'en reste que le nom,
     * on ne peut rien prescrire. Position et bloc sont posés par l'appelant ; rien
     * n'est persisté ici hors des séries détaillées (cascade de l'exercice).
     */
    public function prescribeFromLog(LoggedExercise $logged): ?PrescribedExercise
    {
        $exercise = $logged->getExercise();
        if (null === $exercise) {
            return null;
        }

        $prescribed = (new PrescribedExercise())
            ->setExercise($exercise)
            ->setPrescriptionType($this->typeOf($logged));
        $this->applyLogged($prescribed, $logged);

        // Aucune série chiffrée : on garde au moins le nombre de séries faites.
        if (null === $prescribed->getSets()) {
            $prescribed->setSets(max(1, $logged->getLoggedSets()->count()));
        }

        return $prescribed;
    }

    /**
     * Reporte le réalisé d'un exercice sur sa copie prescrite, selon la règle
     * de la classe (séries chiffrées, échauffement gardé, mode simple si tout
     * est identique). Public pour la copie d'une séance d'ami (#126,
     * `FriendSessionCopier`), qui part de la même séance faite : une seule
     * écriture de « reprendre ce qui a été fait ».
     *
     * Rend `false` quand la ligne a été remplacée sans qu'on puisse reprendre le
     * remplaçant (aucune série, ou exercice supprimé depuis) : elle garde alors
     * son prescrit, que personne n'a fait.
     */
    public function applyLogged(PrescribedExercise $target, LoggedExercise $logged): bool
    {
        if ($logged->isSkipped() || !\in_array($target->getPrescriptionType(), self::LOGGABLE, true)) {
            return true;
        }

        if ($logged->replaces($target->getExercise())) {
            if (null === $logged->getExercise() || $logged->getLoggedSets()->isEmpty()) {
                return false;
            }

            // Rien du prévu ne vaut pour un autre exercice, sauf le repos et le RPE.
            $this->clearDetailedSets($target);
            $target
                ->setExercise($logged->getExercise())
                ->setPrescriptionType($this->typeOf($logged))
                ->setSets($logged->getLoggedSets()->count())
                ->setReps(null)
                ->setWeightKg(null)
                ->setDurationSeconds(null)
                ->setNotes(null);
        }

        $sets = array_values(array_filter(
            $logged->getLoggedSets()->toArray(),
            static fn (LoggedSet $set) => ($set->getReps() ?? 0) > 0 || ($set->getDurationSeconds() ?? 0) > 0,
        ));
        if ([] === $sets) {
            return true;
        }
        usort($sets, static fn (LoggedSet $a, LoggedSet $b) => $a->getPosition() <=> $b->getPosition());

        $this->clearDetailedSets($target);

        if ($this->isUniform($sets)) {
            $target
                ->setSets(\count($sets))
                ->setReps($sets[0]->getReps())
                ->setWeightKg($sets[0]->getWeightKg())
                ->setDurationSeconds($sets[0]->getDurationSeconds());

            return true;
        }

        foreach ($sets as $position => $set) {
            $prescribed = (new PrescribedSet())
                ->setPosition($position)
                ->setSetType($set->getSetType())
                ->setReps($set->getReps())
                ->setWeightKg($set->getWeightKg())
                ->setDurationSeconds($set->getDurationSeconds());
            $target->addDetailedSet($prescribed);
            $this->entityManager->persist($prescribed);
        }

        $this->setSynchronizer->syncScalarFromDetailed($target);

        return true;
    }

    /**
     * La copie est déjà persistée : une série retirée doit être désinscrite
     * explicitement, l'orphanRemoval ne vaut que pour une entité déjà en base.
     */
    private function clearDetailedSets(PrescribedExercise $target): void
    {
        foreach ($target->getDetailedSets()->toArray() as $old) {
            $target->removeDetailedSet($old);
            $this->entityManager->remove($old);
        }
    }

    /** Des durées sans répétitions : une planche, un gainage. Le reste se compte. */
    private function typeOf(LoggedExercise $logged): PrescriptionType
    {
        $sets = $logged->getLoggedSets();
        $hasReps = $sets->exists(static fn (int $i, LoggedSet $set): bool => ($set->getReps() ?? 0) > 0);
        $hasTime = $sets->exists(static fn (int $i, LoggedSet $set): bool => ($set->getDurationSeconds() ?? 0) > 0);

        return !$hasReps && $hasTime ? PrescriptionType::SETS_TIME : PrescriptionType::SETS_REPS;
    }

    /**
     * Mode simple possible : uniquement des séries NORMAL, toutes aux mêmes
     * valeurs. Un échauffement ou un type particulier (drop set, échec) ne se
     * dit qu'en mode détaillé.
     *
     * @param non-empty-list<LoggedSet> $sets
     */
    private function isUniform(array $sets): bool
    {
        $first = $sets[0];
        foreach ($sets as $set) {
            if (SetType::NORMAL !== $set->getSetType()
                || $set->getReps() !== $first->getReps()
                || $set->getWeightKg() !== $first->getWeightKg()
                || $set->getDurationSeconds() !== $first->getDurationSeconds()) {
                return false;
            }
        }

        return true;
    }
}
