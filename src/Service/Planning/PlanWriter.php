<?php

declare(strict_types=1);

namespace App\Service\Planning;

use App\Entity\Goal;
use App\Entity\PlanItem;
use App\Entity\PlanTemplate;
use App\Entity\User;
use App\Entity\Workout;
use App\Http\Planning\PlanInput;
use App\Http\Planning\SessionInput;
use App\Repository\GoalRepository;
use App\Repository\PlanItemRepository;
use App\Repository\WorkoutRepository;
use App\Service\PlanScheduler;
use App\Service\SlugGenerator;
use App\Service\WorkoutCloner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Un plan entier, remplacé par celui du téléphone (`PUT /api/plans/{uuid}`).
 *
 * Les cases se reconnaissent à leur identifiant : une case gardée garde sa séance
 * datée, une case retirée laisse le réalisé en place, une case déplacée emmène sa
 * date avec elle. Une séance inchangée n'est pas réécrite.
 *
 * Comme sur le site, chaque case porte sa propre copie, rattachée à une séance de
 * la bibliothèque : une séance composée dans le plan y entre donc aussi.
 */
final class PlanWriter
{
    /** @var array<string, Workout|null> la souche de chaque lignée, le temps d'un envoi */
    private array $roots = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WorkoutWriter $workouts,
        private readonly PlanDocument $documents,
        private readonly PlanCellRemover $remover,
        private readonly PlanScheduler $scheduler,
        private readonly PlanItemRepository $items,
        private readonly WorkoutRepository $library,
        private readonly GoalRepository $goals,
        private readonly WorkoutCloner $cloner,
        private readonly SlugGenerator $slugs,
    ) {
    }

    /**
     * @throws CannotWriteException
     */
    public function write(PlanTemplate $plan, PlanInput $input, User $viewer): void
    {
        $this->roots = [];
        $this->em->wrapInTransaction(function () use ($plan, $input, $viewer): void {
            $this->describe($plan, $input, $viewer);
            $this->em->persist($plan);
            $this->writeCells($plan, $input, $viewer);
        });
    }

    private function describe(PlanTemplate $plan, PlanInput $input, User $viewer): void
    {
        $title = trim($input->name);
        if (null === $plan->getId() || !$this->slugs->derivesFrom($plan->getSlug(), $title)) {
            $plan->setSlug($this->slugs->generate($title, PlanTemplate::class));
        }
        $plan->setTitle($title)->setDescription(WorkoutWriter::text($input->description))->setDurationWeeks(\count($input->weeks));
        if ($plan->getOwner() === $viewer) {
            $plan->setNotes(WorkoutWriter::text($input->notes));
        }

        $wanted = [] === $input->goals ? [] : $this->goals->findBy(['id' => $input->goals, 'owner' => $plan->getOwner()]);
        foreach ($plan->getGoals()->toArray() as $goal) {
            if (!\in_array($goal, $wanted, true)) {
                $plan->removeGoal($goal);
            }
        }
        array_walk($wanted, static fn (Goal $goal) => $plan->addGoal($goal));
    }

    private function writeCells(PlanTemplate $plan, PlanInput $input, User $viewer): void
    {
        $sent = self::sent($input);
        $existing = [];
        foreach ($plan->getPlanItems() as $item) {
            $existing[$item->getUuid()->toRfc4122()] = $item;
        }
        $new = array_diff_key($sent, $existing);
        if ([] !== $new && [] !== $this->items->findByUuids(array_keys($new))) {
            throw new CannotWriteException('Une séance de ce plan appartient déjà à un autre plan.');
        }

        $orphans = [];
        foreach (array_diff_key($existing, $sent) as $gone) {
            $orphans[] = $this->remover->detach($plan, $gone);
        }

        $changed = array_filter($sent, fn (array $cell, string $id): bool => !isset($existing[$id])
            || null === $existing[$id]->getWorkout()
            || Revision::of($cell[0]) !== Revision::of($this->documents->cell($existing[$id], $viewer)), \ARRAY_FILTER_USE_BOTH);
        $exercises = $this->workouts->exercisesOf(array_column($changed, 0));
        $this->rememberRoots($sent, $existing);

        $moved = [];
        foreach ($sent as $id => [$session, $week, $day]) {
            $item = $existing[$id] ?? null;
            if (null === $item) {
                $item = (new PlanItem())->setUuid($session->uuid());
                $plan->addPlanItem($item);
            } elseif ($item->getWeekNumber() !== $week || $item->getDayOfWeek() !== $day) {
                $moved[] = $item;
            }
            $item->setWeekNumber($week)->setDayOfWeek($day);
            if (isset($changed[$id])) {
                $item->setNotes(WorkoutWriter::text($session->note));
                $this->workouts->write($this->copyFor($item, $session, $plan->getOwner() ?? $viewer, $exercises, $viewer), $session, $exercises, $viewer);
            }
        }
        $this->em->flush();

        // Après le flush : le retrait des séances datées doit précéder la cascade.
        foreach (array_filter($orphans) as $orphan) {
            $this->em->remove($orphan);
        }
        $this->em->flush();

        $owner = $plan->getOwner() ?? $viewer;
        foreach ($moved as $item) {
            $this->scheduler->rescheduleItem($item, $owner);
        }
        $this->scheduler->resync($plan, $owner);
    }

    /**
     * @return array<string, array{SessionInput, int, int}> par identifiant : la séance, sa semaine et son jour, à partir de 1
     */
    private static function sent(PlanInput $input): array
    {
        $sent = [];
        $week = 0;
        foreach ($input->weeks as $weekInput) {
            ++$week;
            $day = 0;
            foreach ($weekInput->days as $sessions) {
                ++$day;
                foreach ($sessions as $session) {
                    $id = $session->uuid()->toRfc4122();
                    if (isset($sent[$id])) {
                        throw new CannotWriteException('Deux séances du plan portent le même identifiant.');
                    }
                    $sent[$id] = [$session, $week, $day];
                }
            }
        }

        return $sent;
    }

    /**
     * La séance à remplir pour cette case. Une case ancienne peut encore pointer
     * la bibliothèque elle-même : on lui donne sa copie, sans quoi corriger le
     * plan corrigerait la bibliothèque.
     *
     * @param array<string, \App\Entity\Exercise> $exercises
     */
    private function copyFor(PlanItem $item, SessionInput $session, User $owner, array $exercises, User $viewer): Workout
    {
        $current = $item->getWorkout();
        if (null !== $current && $current->isPlanLocal()) {
            return $current;
        }
        if (null !== $current) {
            $copy = $this->cloner->cloneWorkout($current, $owner, $current->getTitle(), true);
        } else {
            $copy = (new Workout())->setOwner($owner)->setPlanLocal(true)->setOrigin($this->root($session, $owner, $exercises, $viewer));
            $this->em->persist($copy);
        }
        $item->setWorkout($copy);

        return $copy;
    }

    /**
     * Une case déjà là sait de quelle séance elle vient, même si le téléphone la
     * nomme par une lignée que le site ne connaît pas (plan reçu d'un autre).
     *
     * @param array<string, array{SessionInput, int, int}> $sent
     * @param array<string, PlanItem>                      $existing
     */
    private function rememberRoots(array $sent, array $existing): void
    {
        foreach ($sent as $id => [$session]) {
            $origin = isset($existing[$id]) ? $existing[$id]->getWorkout()?->getOrigin() : null;
            if (null !== $origin) {
                $this->roots[$session->lineageUuid()->toRfc4122()] ??= $origin;
            }
        }
    }

    /**
     * @param array<string, \App\Entity\Exercise> $exercises
     */
    private function root(SessionInput $session, User $owner, array $exercises, User $viewer): Workout
    {
        $lineage = $session->lineageUuid();

        return $this->roots[$lineage->toRfc4122()] ??= $this->findRoot($lineage, $owner) ?? $this->createRoot($session, $lineage, $owner, $exercises, $viewer);
    }

    private function findRoot(Uuid $lineage, User $owner): ?Workout
    {
        $known = $this->library->findOneBy(['uuid' => $lineage]);
        if (null === $known || $known->getOwner() !== $owner) {
            return null;
        }

        return $known->isPlanLocal() ? $known->getOrigin() : $known;
    }

    /**
     * @param array<string, \App\Entity\Exercise> $exercises
     */
    private function createRoot(SessionInput $session, Uuid $lineage, User $owner, array $exercises, User $viewer): Workout
    {
        $root = (new Workout())->setOwner($owner);
        $taken = $this->library->findOneBy(['uuid' => $lineage]);
        if (null === $taken) {
            $root->setUuid($lineage);
        } elseif ($taken->isPlanLocal() && $taken->getOwner() === $owner) {
            // Sa séance de bibliothèque avait été supprimée : la copie en retrouve une.
            $taken->setOrigin($root);
        }
        $this->workouts->write($root, $session, $exercises, $viewer);
        $this->em->persist($root);

        return $root;
    }
}
