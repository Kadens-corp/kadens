<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use App\Entity\Badge;
use App\Enum\ActivityType;
use App\Enum\Sex;

/**
 * Tout ce que le KondenC (#142) sait d'une personne sur son année, déjà lu en
 * base. Les cartes et le profil n'en sont que des mises en forme : ils se
 * testent sur des faits écrits à la main.
 *
 * @phpstan-type SessionFact array{id: int, date: \DateTimeImmutable, title: string, feeling: int|null}
 * @phpstan-type ExerciseSession array{scheduledId: int, date: \DateTimeImmutable, exerciseId: int|null, workingSets: int, reps: int, tonnageKg: float, loadedSets: int, heavySets: int, e1rm: float}
 * @phpstan-type SportVolume array{activity: ActivityType, meters: int}
 * @phpstan-type BadgeFact array{badge: Badge, level: int, wonAt: \DateTimeImmutable}
 * @phpstan-type PlanTally array{sessions: int, held: int, exceeded: int, lightened: int, skipped: int, offProgram: int}
 */
final readonly class KondencFacts
{
    public const array NO_PLAN = ['sessions' => 0, 'held' => 0, 'exceeded' => 0, 'lightened' => 0, 'skipped' => 0, 'offProgram' => 0];

    /**
     * @param list<SessionFact>                                                          $sessions         les séances faites, de la plus ancienne à la plus récente
     * @param array<int, ActivityType>                                                   $natures          activité dominante par séance
     * @param array{label: string, sessions: int}|null                                   $bestMonth
     * @param array<int, int>                                                            $gymSeconds       durée active par séance de salle suivie en direct
     * @param list<ExerciseSession>                                                      $exerciseSessions une ligne par (séance, exercice)
     * @param array<int, string>                                                         $exerciseNames
     * @param array<string, int>                                                         $setsByArea
     * @param list<SportVolume>                                                          $sports           sports d'endurance pratiqués
     * @param list<array{scheduledId: int, date: \DateTimeImmutable, exerciseId: int}>   $records
     * @param PlanTally                                                                  $plan             exercices des séances qui avaient un programme
     * @param array<string, int>                                                         $skipped          nombre de fois sauté, par nom d'exercice
     * @param list<BadgeFact>                                                            $badges           gagnés dans l'année, et titres tenus à la fin
     */
    public function __construct(
        public KondencEdition $edition,
        public ?Sex $sex = null,
        public array $sessions = [],
        public array $natures = [],
        public int $activeDays = 0,
        public int $bestStreak = 0,
        public ?array $bestMonth = null,
        public int $unloggedStrength = 0,
        public array $gymSeconds = [],
        public int $watchSeconds = 0,
        public float $tonnageKg = 0.0,
        public array $exerciseSessions = [],
        public array $exerciseNames = [],
        public array $setsByArea = [],
        public array $sports = [],
        public int $elevation = 0,
        public array $records = [],
        public array $plan = self::NO_PLAN,
        public array $skipped = [],
        public ?\DateTimeImmutable $badgesLaunch = null,
        public array $badges = [],
    ) {
    }

    public function withBadgesLaunch(\DateTimeImmutable $launch): self
    {
        // `clone($this, [...])` attend PHP 8.5 ; la CI et le serveur sont en 8.4.
        return new self(...[...get_object_vars($this), 'badgesLaunch' => $launch]);
    }

    /**
     * Séances faites par mois, du mois de la première séance au dernier mois de
     * la fenêtre, trous compris.
     *
     * @return array<string, int> indexé par « AAAA-MM »
     */
    public function sessionsByMonth(): array
    {
        if ([] === $this->sessions) {
            return [];
        }

        $months = [];
        $month = $this->sessions[0]['date']->modify('first day of this month');
        $last = $this->edition->period->end->format('Y-m');
        while ($month->format('Y-m') <= $last) {
            $months[$month->format('Y-m')] = 0;
            $month = $month->modify('+1 month');
        }

        foreach ($this->sessions as $session) {
            $months[$session['date']->format('Y-m')] = ($months[$session['date']->format('Y-m')] ?? 0) + 1;
        }

        return $months;
    }

    /**
     * Les mois entiers seulement : ni celui de la première séance (commencé en
     * route), ni celui en cours. Un mois incomplet n'est pas un mois creux.
     *
     * @return array<string, int>
     */
    public function fullMonths(): array
    {
        $months = $this->sessionsByMonth();
        if ([] === $months) {
            return [];
        }

        $first = $this->sessions[0]['date'];
        if ((int) $first->format('j') > 7) {
            unset($months[$first->format('Y-m')]);
        }
        if ($this->edition->ongoing) {
            unset($months[$this->edition->period->end->format('Y-m')]);
        }

        return $months;
    }

    /** @return array{active: int, total: int} semaines depuis la première séance de l'année */
    public function weeks(): array
    {
        if ([] === $this->sessions) {
            return ['active' => 0, 'total' => 0];
        }

        $active = [];
        foreach ($this->sessions as $session) {
            $active[$session['date']->format('o-W')] = true;
        }

        // En UTC : un changement d'heure ferait perdre un jour au compte.
        $utc = new \DateTimeZone('UTC');
        $monday = static fn (\DateTimeImmutable $day): \DateTimeImmutable => (new \DateTimeImmutable($day->format('Y-m-d'), $utc))->modify('monday this week');
        $end = $this->edition->period->end;
        $total = intdiv((int) $monday($this->sessions[0]['date'])->diff($monday($end))->days, 7) + 1;

        // La semaine en cours, encore vide, ne casse pas une régularité.
        if ($this->edition->ongoing && !isset($active[$end->format('o-W')])) {
            --$total;
        }

        return ['active' => \count($active), 'total' => max(\count($active), $total)];
    }

    /** @return array<int, float> tonnage par séance */
    public function tonnageBySession(): array
    {
        $totals = [];
        foreach ($this->exerciseSessions as $row) {
            $totals[$row['scheduledId']] = ($totals[$row['scheduledId']] ?? 0.0) + $row['tonnageKg'];
        }

        return array_filter($totals, static fn (float $kg): bool => $kg > 0);
    }

    /**
     * Les séances de chaque exercice encore nommable.
     *
     * @return array<int, list<ExerciseSession>>
     */
    public function byExercise(): array
    {
        $rows = [];
        foreach ($this->exerciseSessions as $row) {
            if (null !== $row['exerciseId'] && isset($this->exerciseNames[$row['exerciseId']])) {
                $rows[$row['exerciseId']][] = $row;
            }
        }

        return $rows;
    }

    /** @return array<int, \DateTimeImmutable> */
    public function dates(): array
    {
        return array_column($this->sessions, 'date', 'id');
    }
}
