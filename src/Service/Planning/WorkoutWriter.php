<?php

declare(strict_types=1);

namespace App\Service\Planning;

use App\Entity\Block;
use App\Entity\Exercise;
use App\Entity\PrescribedExercise;
use App\Entity\PrescribedSet;
use App\Entity\User;
use App\Entity\Workout;
use App\Http\Planning\BlockInput;
use App\Http\Planning\SessionInput;
use App\Http\Planning\StepInput;
use App\Repository\ExerciseRepository;
use App\Security\Voter\ExerciseVoter;
use App\Service\SlugGenerator;
use App\Service\WorkoutEstimator;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Le contenu d'une séance, remplacé par celui du téléphone.
 *
 * Les lignes gardées gardent leur identité : le réalisé pointe la ligne qu'il a
 * suivie (`LoggedExercise::sourcePrescribedExercise`), et tout recréer couperait
 * ce lien à chaque retouche. Dans un bloc, une ligne se reconnaît à son exercice
 * et à son rang parmi les lignes du même exercice.
 */
final class WorkoutWriter
{
    public function __construct(
        private readonly ExerciseRepository $exercises,
        private readonly Security $security,
        private readonly WorkoutEstimator $estimator,
        private readonly SlugGenerator $slugs,
    ) {
    }

    /**
     * Les exercices cités, en une requête. À appeler une fois pour tout un plan.
     *
     * @param iterable<SessionInput> $sessions
     *
     * @return array<string, Exercise>
     *
     * @throws CannotWriteException
     */
    public function exercisesOf(iterable $sessions): array
    {
        $keys = [];
        foreach ($sessions as $session) {
            foreach ($session->blocks as $block) {
                foreach ($block->exercises as $step) {
                    $keys[$step->exercise] = true;
                }
            }
        }
        $keys = array_map(strval(...), array_keys($keys));

        $found = $this->exercises->findByKeys($keys);
        foreach ($keys as $key) {
            if (!isset($found[$key]) || !$this->security->isGranted(ExerciseVoter::VIEW, $found[$key])) {
                throw new CannotWriteException('Un exercice n\'existe plus sur le site. Remplace-le, puis renvoie.');
            }
        }

        return $found;
    }

    /**
     * @param array<string, Exercise> $exercises
     */
    public function write(Workout $workout, SessionInput $input, array $exercises, User $viewer): void
    {
        $title = trim($input->title);
        if (null === $workout->getId()) {
            // Les copies d'une même séance portent toutes le même titre : numéroter
            // leur slug coûterait une requête par copie déjà là.
            $workout->setSlug($workout->isPlanLocal()
                ? $this->slugs->base($title).'-'.substr($workout->getUuid()->toRfc4122(), -12)
                : $this->slugs->generate($title, Workout::class));
        } elseif (!$workout->isPlanLocal() && !$this->slugs->derivesFrom($workout->getSlug(), $title)) {
            $workout->setSlug($this->slugs->generate($title, Workout::class));
        }

        $workout->setTitle($title)->setDescription(self::text($input->description));
        if ($workout->getOwner() === $viewer) {
            $workout->setNotes(self::text($input->notes));
        }

        $blocks = $workout->getBlocks()->toArray();
        usort($blocks, static fn (Block $a, Block $b): int => $a->getPosition() <=> $b->getPosition());
        foreach ($input->blocks as $position => $blockInput) {
            $block = $blocks[$position] ?? new Block();
            $block->setRole($blockInput->blockRole())->setRounds($blockInput->rounds)->setLabel(self::text($blockInput->label))->setPosition($position);
            $workout->addBlock($block);
            $this->writeLines($block, $blockInput, $exercises);
        }
        foreach (\array_slice($blocks, \count($input->blocks)) as $extra) {
            $workout->removeBlock($extra);
        }

        $workout->setEstimatedDurationMinutes($this->estimator->estimateMinutes($workout));
    }

    /**
     * @param array<string, Exercise> $exercises
     */
    private function writeLines(Block $block, BlockInput $input, array $exercises): void
    {
        $lines = $block->getPrescribedExercises()->toArray();
        usort($lines, static fn (PrescribedExercise $a, PrescribedExercise $b): int => $a->getPosition() <=> $b->getPosition());
        /** @var array<string, list<PrescribedExercise>> $known */
        $known = [];
        foreach ($lines as $line) {
            $known[(string) $line->getExercise()?->getKey()][] = $line;
        }

        $steps = $input->exercises;
        $group = 0;
        $kept = [];
        foreach ($steps as $position => $step) {
            $line = isset($known[$step->exercise]) ? array_shift($known[$step->exercise]) : null;
            $line ??= new PrescribedExercise();
            $kept[] = $line;

            $follows = $position > 0 && $step->linked;
            $leads = $steps[$position + 1]->linked ?? false;
            if ($leads && !$follows) {
                ++$group;
            }
            $this->fill($line, $step, $exercises[$step->exercise]);
            $line->setPosition($position)->setSupersetGroup($follows || $leads ? $group : null);
            $block->addPrescribedExercise($line);
        }
        foreach ($lines as $line) {
            if (!\in_array($line, $kept, true)) {
                $block->removePrescribedExercise($line);
            }
        }
    }

    private function fill(PrescribedExercise $line, StepInput $step, Exercise $exercise): void
    {
        $line->setExercise($exercise)
            ->setPrescriptionType($step->prescriptionType())
            ->setSets($step->sets)
            ->setReps($step->reps)
            ->setWeightKg($step->weightKg)
            ->setDurationSeconds($step->durationSeconds)
            ->setDistanceMeters($step->distanceMeters)
            ->setPaceSecondsPerKm($step->paceSecondsPerKm)
            ->setTargetReps($step->targetReps)
            ->setCapSeconds($step->capSeconds)
            ->setIntensityZone(null === $step->zone ? null : 'z'.$step->zone)
            ->setRpe($step->rpe)
            ->setRestSeconds($step->restSeconds)
            ->setNotes(self::text($step->notes));

        $sets = $line->getDetailedSets()->toArray();
        usort($sets, static fn (PrescribedSet $a, PrescribedSet $b): int => $a->getPosition() <=> $b->getPosition());
        foreach ($step->detailed as $position => $setInput) {
            $set = $sets[$position] ?? new PrescribedSet();
            $set->setPosition($position)->setSetType($setInput->setType())
                ->setReps($setInput->reps)->setWeightKg($setInput->weightKg)->setDurationSeconds($setInput->durationSeconds);
            $line->addDetailedSet($set);
        }
        foreach (\array_slice($sets, \count($step->detailed)) as $extra) {
            $line->removeDetailedSet($extra);
        }
        if ($line->hasDetailedSets()) {
            $line->setSets($line->getWorkingSetCount());
        }
    }

    public static function text(string $value): ?string
    {
        $value = trim($value);

        return '' === $value ? null : $value;
    }
}
