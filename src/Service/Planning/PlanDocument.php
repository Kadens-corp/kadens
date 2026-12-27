<?php

declare(strict_types=1);

namespace App\Service\Planning;

use App\Entity\Block;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\PlanItem;
use App\Entity\PlanTemplate;
use App\Entity\PrescribedExercise;
use App\Entity\PrescribedSet;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\IntensityZone;
use App\Enum\ScheduledStatus;
use App\Repository\ImportedActivityRepository;
use App\Repository\ScheduledWorkoutRepository;
use App\Service\LogComparator;
use App\Service\PlanScheduler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Un plan ou une séance, écrit comme Kadens Plan le lit : la forme de
 * `App\Http\Planning`, plus ce que le site sait seul (calendrier, lien, version).
 *
 * **Les notes privées ne partent que vers leur propriétaire.** Le coach reçoit le
 * document sans, et ce qu'il renvoie ne peut pas les effacer (`WorkoutWriter`).
 *
 * @phpstan-type SessionDocument array<string, mixed>
 */
final class PlanDocument
{
    public function __construct(
        private readonly ScheduledWorkoutRepository $scheduled,
        private readonly ImportedActivityRepository $activities,
        private readonly PlanScheduler $scheduler,
        private readonly UrlGeneratorInterface $urls,
        private readonly LogComparator $comparator,
    ) {
    }

    /**
     * Le plan, sans ce que le site y ajoute : ce sur quoi porte l'empreinte.
     *
     * @return array<string, mixed>
     */
    public function content(PlanTemplate $plan, User $viewer): array
    {
        $items = $plan->getPlanItems()->toArray();
        $weekCount = max(1, (int) $plan->getDurationWeeks());
        foreach ($items as $item) {
            $weekCount = max($weekCount, (int) $item->getWeekNumber());
        }
        usort($items, static fn (PlanItem $a, PlanItem $b): int => ($a->getId() ?? \PHP_INT_MAX) <=> ($b->getId() ?? \PHP_INT_MAX));

        $weeks = array_fill(0, $weekCount, ['days' => array_fill(0, 7, [])]);
        foreach ($items as $item) {
            if (null !== $item->getWorkout()) {
                $weeks[(int) $item->getWeekNumber() - 1]['days'][(int) $item->getDayOfWeek() - 1][] = $this->cell($item, $viewer);
            }
        }

        $goals = [];
        foreach ($plan->getGoals() as $goal) {
            $goals[] = (int) $goal->getId();
        }
        sort($goals);

        return [
            'name' => (string) $plan->getTitle(),
            'weeks' => $weeks,
            'description' => (string) $plan->getDescription(),
            'notes' => $plan->getOwner() === $viewer ? (string) $plan->getNotes() : '',
            'goals' => $goals,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function plan(PlanTemplate $plan, User $viewer): array
    {
        $content = $this->content($plan, $viewer);
        $revision = Revision::of($content);
        $owner = $plan->getOwner() ?? $viewer;

        $calendar = [];
        $dated = $this->scheduled->findPlanWithLog($plan, $owner);
        $endurance = $this->activities->enduranceTotalsForScheduledIds(array_map(static fn (ScheduledWorkout $one): int => (int) $one->getId(), $dated));
        foreach ($dated as $scheduled) {
            $item = $scheduled->getSourcePlanItem();
            if (null !== $item) {
                $calendar[$item->getUuid()->toRfc4122()] = $this->onCalendar($scheduled, $endurance[(int) $scheduled->getId()] ?? []);
            }
        }
        foreach ($content['weeks'] as &$week) {
            foreach ($week['days'] as &$day) {
                foreach ($day as &$session) {
                    $session['calendar'] = $calendar[$session['id']] ?? null;
                }
            }
        }
        unset($week, $day, $session);

        return [
            'id' => $plan->getUuid()->toRfc4122(),
            'athlete' => self::athleteId($plan->getOwner(), $viewer),
            ...$content,
            'server' => [
                'revision' => $revision,
                'calendarStamp' => $this->scheduled->calendarStamps([$plan])[(int) $plan->getId()] ?? '',
                'shareUrl' => $this->shareUrl($plan, $viewer),
                'startsOn' => $this->scheduler->startDate($plan, $owner)?->format('Y-m-d'),
            ],
        ];
    }

    /**
     * Une séance de la bibliothèque.
     *
     * @return array{session: SessionDocument, athlete: int|null, revision: string, shareUrl: string|null}
     */
    public function saved(Workout $workout, User $viewer): array
    {
        $session = $this->session($workout, $viewer);

        return [
            'session' => $session,
            'athlete' => self::athleteId($workout->getOwner(), $viewer),
            'revision' => Revision::of($session),
            'shareUrl' => $this->shareUrl($workout, $viewer),
        ];
    }

    /**
     * @return SessionDocument
     */
    public function session(Workout $workout, User $viewer): array
    {
        $blocks = $workout->getBlocks()->toArray();
        usort($blocks, static fn (Block $a, Block $b): int => $a->getPosition() <=> $b->getPosition());

        return [
            'id' => $workout->getUuid()->toRfc4122(),
            'title' => (string) $workout->getTitle(),
            'description' => (string) $workout->getDescription(),
            'notes' => $workout->getOwner() === $viewer ? (string) $workout->getNotes() : '',
            'blocks' => array_map(self::block(...), $blocks),
            'lineage' => ($workout->getOrigin() ?? $workout)->getUuid()->toRfc4122(),
        ];
    }

    /**
     * La case d'un plan : la séance qu'elle porte, sous l'identité de la case.
     *
     * @return SessionDocument
     */
    public function cell(PlanItem $item, User $viewer): array
    {
        $workout = $item->getWorkout() ?? throw new \LogicException('Case sans séance.');

        return ['id' => $item->getUuid()->toRfc4122(), 'note' => (string) $item->getNotes()] + $this->session($workout, $viewer);
    }

    /** L'athlète à qui appartient le contenu, `null` quand c'est le lecteur. */
    public static function athleteId(?User $owner, User $viewer): ?int
    {
        return null === $owner || $owner === $viewer ? null : (int) $owner->getId();
    }

    /** Le lien ne regarde que le propriétaire : lui seul l'ouvre et le coupe. */
    private function shareUrl(PlanTemplate|Workout $subject, User $viewer): ?string
    {
        if (null === $subject->getShareToken() || $subject->getOwner() !== $viewer) {
            return null;
        }

        return $this->urls->generate(
            $subject instanceof PlanTemplate ? 'app_public_share_plan' : 'app_public_share',
            ['token' => $subject->getShareToken()],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function block(Block $block): array
    {
        $lines = $block->getPrescribedExercises()->toArray();
        usort($lines, static fn (PrescribedExercise $a, PrescribedExercise $b): int => $a->getPosition() <=> $b->getPosition());

        $exercises = [];
        $previous = null;
        foreach ($lines as $line) {
            if (null === $line->getExercise()) {
                continue;
            }
            $exercises[] = self::step($line, null !== $previous && null !== $line->getSupersetGroup() && $line->getSupersetGroup() === $previous->getSupersetGroup());
            $previous = $line;
        }

        return [
            'role' => $block->getRole()->value ?? 'main',
            'rounds' => max(1, $block->getRounds()),
            'label' => (string) $block->getLabel(),
            'exercises' => $exercises,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function step(PrescribedExercise $line, bool $linked): array
    {
        $sets = $line->getDetailedSets()->toArray();
        usort($sets, static fn (PrescribedSet $a, PrescribedSet $b): int => $a->getPosition() <=> $b->getPosition());
        $zone = IntensityZone::tryFrom((string) $line->getIntensityZone());

        return [
            'exercise' => $line->getExercise()?->getKey(),
            'type' => $line->getPrescriptionType()->value ?? 'sets_reps',
            'sets' => [] === $sets ? $line->getSets() : $line->getWorkingSetCount(),
            'reps' => $line->getReps(),
            'weightKg' => $line->getWeightKg(),
            'durationSeconds' => $line->getDurationSeconds(),
            'distanceMeters' => $line->getDistanceMeters(),
            'paceSecondsPerKm' => $line->getPaceSecondsPerKm(),
            'targetReps' => $line->getTargetReps(),
            'capSeconds' => $line->getCapSeconds(),
            'zone' => null === $zone ? null : (int) substr($zone->value, 1),
            'rpe' => $line->getRpe(),
            'restSeconds' => $line->getRestSeconds(),
            'notes' => (string) $line->getNotes(),
            'linked' => $linked,
            'detailed' => array_map(static fn (PrescribedSet $set): array => [
                'type' => $set->getSetType()->value,
                'reps' => $set->getReps(),
                'weightKg' => $set->getWeightKg(),
                'durationSeconds' => $set->getDurationSeconds(),
            ], $sets),
        ];
    }

    /**
     * @param array<string, array{meters: int, seconds: int}> $endurance les activités importées, par activité
     *
     * @return array{date: string, status: string, done: list<array<string, mixed>>}
     */
    private function onCalendar(ScheduledWorkout $scheduled, array $endurance): array
    {
        $done = [];
        if (ScheduledStatus::DONE === $scheduled->getStatus()) {
            $seen = [];
            foreach ($this->comparator->compare($scheduled) as $line) {
                $planned = $line['planned']['exercise'] ?? null;
                $rank = null;
                if (null !== $planned) {
                    $rank = $seen[$planned->getKey()] ?? 0;
                    $seen[$planned->getKey()] = $rank + 1;
                }
                $logged = $line['logged'];
                $key = $logged?->getExercise()?->getKey();
                $summary = null === $logged || null === $key || $logged->isSkipped() ? null : self::usualSet($logged);
                if (null !== $logged && null !== $summary) {
                    // Remplacé par un autre au pied de la machine, il n'est plus la ligne prévue.
                    $done[] = ['exercise' => $key, 'rank' => $planned?->getKey() === $key ? $rank : null, ...$summary, 'lines' => self::workingSets($logged)];
                }
            }
            // Une sortie importée est un total : on la compte sur le premier
            // exercice de son activité.
            foreach ($scheduled->getSourcePlanItem()?->getWorkout()?->getBlocks() ?? [] as $block) {
                foreach ($block->getPrescribedExercises() as $line) {
                    $activity = $line->getExercise()?->getActivity()->value ?? '';
                    if (isset($endurance[$activity])) {
                        $done[] = [
                            'exercise' => $line->getExercise()?->getKey(),
                            'rank' => 0,
                            'sets' => 1,
                            'distanceMeters' => $endurance[$activity]['meters'] ?: null,
                            'durationSeconds' => $endurance[$activity]['seconds'] ?: null,
                        ];
                        unset($endurance[$activity]);
                    }
                }
            }
        }

        return [
            'date' => $scheduled->getScheduledDate()->format('Y-m-d'),
            'status' => $scheduled->getStatus()->value,
            'done' => $done,
        ];
    }

    /**
     * Un exercice fait, en une ligne : le nombre de séries de travail, et les
     * valeurs les plus répétées. À égalité, la plus lourde.
     *
     * @return array{sets: int, reps: int|null, weightKg: float|null, durationSeconds: int|null}|null
     */
    public static function usualSet(LoggedExercise $logged): ?array
    {
        $groups = [];
        $total = 0;
        foreach ($logged->getLoggedSets() as $set) {
            if (!$set->getSetType()->countsAsWorking()) {
                continue;
            }
            ++$total;
            $groups[$set->getReps().'/'.$set->getWeightKg().'/'.$set->getDurationSeconds()][] = $set;
        }
        if ([] === $groups) {
            return null;
        }
        usort($groups, static fn (array $a, array $b): int => [\count($b), $b[0]->getWeightKg()] <=> [\count($a), $a[0]->getWeightKg()]);
        /** @var LoggedSet $usual */
        $usual = $groups[0][0];

        return ['sets' => $total, 'reps' => $usual->getReps(), 'weightKg' => $usual->getWeightKg(), 'durationSeconds' => $usual->getDurationSeconds()];
    }

    /**
     * Les séries de travail, une à une et dans l'ordre : « 8, 8, 6, 5 » ne se lit pas
     * dans un résumé.
     *
     * @return list<array{type: string, reps: int|null, weightKg: float|null, durationSeconds: int|null}>
     */
    private static function workingSets(LoggedExercise $logged): array
    {
        $lines = [];
        foreach ($logged->getLoggedSets() as $set) {
            if ($set->getSetType()->countsAsWorking()) {
                $lines[] = ['type' => $set->getSetType()->value, 'reps' => $set->getReps(), 'weightKg' => $set->getWeightKg(), 'durationSeconds' => $set->getDurationSeconds()];
            }
        }

        return $lines;
    }
}
