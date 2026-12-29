<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Goal;
use App\Entity\PlanTemplate;
use App\Entity\User;
use App\Enum\ScheduledStatus;
use App\Repository\GoalRepository;
use App\Repository\ScheduledWorkoutRepository;

/**
 * L'en-tête de la fiche athlète du coach, commun à ses onglets : quand il s'est
 * entraîné, s'il suit son plan, vers quoi il va. Quelques agrégats, aucune
 * séance hydratée, parce que chaque onglet le paie.
 *
 * @phpstan-type PlanRun array{template: PlanTemplate, anchor: \DateTimeImmutable, week: int, weeks: int}
 */
final readonly class AthleteHeadline
{
    public function __construct(
        private ScheduledWorkoutRepository $scheduledWorkouts,
        private GoalRepository $goals,
    ) {
    }

    /**
     * @return array{lastDone: string|null, weekDone: int, adherence: float|null, goal: Goal|null, run: PlanRun|null}
     */
    public function for(User $athlete, \DateTimeImmutable $today): array
    {
        $last = $this->scheduledWorkouts->lastDoneDate($athlete);
        $week = $this->scheduledWorkouts->countByStatusForOwnerIn($athlete, $today->modify(sprintf('-%d days', LastSevenDays::DAYS - 1)), $today);
        $month = $this->scheduledWorkouts->countByStatusForOwnerBetween(
            $athlete,
            $today->modify('first day of this month'),
            $today->modify('last day of this month'),
        );
        $done = $month[ScheduledStatus::DONE->value] ?? 0;
        $settled = $done + ($month[ScheduledStatus::MISSED->value] ?? 0);

        return [
            'lastDone' => null === $last ? null : DayLabel::since($last, $today),
            'weekDone' => $week[ScheduledStatus::DONE->value] ?? 0,
            'adherence' => $settled > 0 ? $done / $settled : null,
            'goal' => $this->goals->findNextForOwner($athlete),
            'run' => $this->run($athlete, $today),
        ];
    }

    /**
     * Le plan en cours et la semaine où l'on en est, comptée depuis son ancre.
     *
     * @return PlanRun|null
     */
    private function run(User $athlete, \DateTimeImmutable $today): ?array
    {
        $run = $this->scheduledWorkouts->findCurrentPlanRun($athlete, $today);
        if (null === $run) {
            return null;
        }

        $anchor = self::monday($run['anchor'] ?? $run['start']);

        return [
            'template' => $run['template'],
            'anchor' => $anchor,
            'week' => self::weekOf($anchor, $today),
            'weeks' => (int) $run['template']->getDurationWeeks(),
        ];
    }

    /** Le numéro, dans un plan ancré à `$anchor`, de la semaine qui contient `$day`. */
    public static function weekOf(\DateTimeImmutable $anchor, \DateTimeImmutable $day): int
    {
        $days = (int) $anchor->diff(self::monday($day))->format('%r%a');

        return (int) floor($days / 7) + 1;
    }

    private static function monday(\DateTimeImmutable $day): \DateTimeImmutable
    {
        return $day->setTime(0, 0)->modify(sprintf('-%d days', (int) $day->format('N') - 1));
    }
}
