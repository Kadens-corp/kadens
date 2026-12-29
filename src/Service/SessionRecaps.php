<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Exercise;
use App\Entity\ImportedActivity;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Enum\LogDeviation;
use App\Enum\PaceUnit;
use App\Repository\ImportedActivityRepository;
use App\Repository\ScheduledWorkoutRepository;

/**
 * Les dernières séances FAITES d'un athlète, chacune résumée en carte : ce que
 * le coach vient lire en ouvrant sa fiche, sans avoir à ouvrir chaque séance.
 *
 * Rien n'est calculé ici qui ne le soit déjà ailleurs : le volume vient de
 * `LogMetrics`, l'écart au prévu de `LogComparator`, la sortie de la montre
 * d'`ImportedActivityPresenter`, la nature de `SessionNature`. Ce service
 * choisit seulement quoi montrer :
 *
 * - une séance consignée montre ses séries, exercice par exercice, et ne cite le
 *   prévu que là où il a été allégé ou dépassé ;
 * - une sortie importée montre distance, allure et durée ;
 * - une séance cochée sans rien derrière le dit (`bare`), au lieu de se remplir
 *   avec le prescrit (CLAUDE.md §3).
 *
 * @phpstan-type RecapFigure array{label: string, value: string}
 * @phpstan-type RecapLine array{exercise: Exercise|null, name: string, value: string, note: string|null, muted: bool}
 * @phpstan-type SessionRecap array{id: int, dayLabel: string, title: string, activity: ActivityType|null, figures: list<RecapFigure>, lines: list<RecapLine>, more: int, comment: string|null, rating: SessionRating|null, bare: bool}
 */
final readonly class SessionRecaps
{
    public const LIMIT = 3;

    /** Lignes d'exercices par carte ; au-delà, la carte dit combien il en reste. */
    public const MAX_LINES = 6;

    public function __construct(
        private ScheduledWorkoutRepository $scheduledWorkouts,
        private ImportedActivityRepository $importedActivities,
        private SessionNature $natures,
        private LogMetrics $metrics,
        private LogComparator $comparator,
        private LoggedExerciseSummary $summary,
        private ImportedActivityPresenter $presenter,
        private UnitFormatter $units,
    ) {
    }

    /**
     * @return list<SessionRecap>
     */
    public function latest(User $athlete, \DateTimeImmutable $today, int $limit = self::LIMIT): array
    {
        $sessions = $this->scheduledWorkouts->findLatestDoneWithContentAndLog($athlete, $limit);
        $ids = array_map(static fn (ScheduledWorkout $s): int => (int) $s->getId(), $sessions);

        $natures = $this->natures->forSessions($athlete, $sessions);
        $ratings = $this->scheduledWorkouts->ratingsFor($ids);
        $activities = $this->importedActivities->findForScheduledIds($ids);

        $recaps = [];
        foreach ($sessions as $session) {
            $id = (int) $session->getId();
            $imported = $activities[$id] ?? [];
            $lines = $session->hasLog() ? $this->loggedLines($session) : $this->importedLines($session, $imported);
            $comment = trim((string) $session->getCompletionNotes());

            $recaps[] = [
                'id' => $id,
                'dayLabel' => DayLabel::full($session->getScheduledDate(), $today),
                'title' => $session->getDisplayTitle(),
                'activity' => $natures[$id] ?? null,
                'figures' => $session->hasLog() ? $this->loggedFigures($session, $imported) : $this->importedFigures($imported),
                'lines' => \array_slice($lines, 0, self::MAX_LINES),
                'more' => max(0, \count($lines) - self::MAX_LINES),
                'comment' => '' === $comment ? null : $comment,
                'rating' => $ratings[$id] ?? null,
                'bare' => !$session->hasLog() && [] === $imported,
            ];
        }

        return $recaps;
    }

    /**
     * @param list<ImportedActivity> $imported la montre complète la durée quand
     *                                         le téléphone ne l'a pas bornée
     *
     * @return list<RecapFigure>
     */
    private function loggedFigures(ScheduledWorkout $session, array $imported): array
    {
        $summary = $this->metrics->summary($session);
        if (null === $summary) {
            return [];
        }

        $figures = [];
        if ($summary['tonnageKg'] > 0) {
            $figures[] = ['label' => 'Tonnage', 'value' => $this->units->tonnage($summary['tonnageKg'])];
        }
        $figures[] = ['label' => $summary['workingSets'] > 1 ? 'Séries' : 'Série', 'value' => (string) $summary['workingSets']];

        // Sous la minute, ce n'est pas une durée mais une fin posée trop tôt
        // (même silence que la ligne de journal).
        $seconds = $summary['durationSeconds'] ?? 0;
        if ($seconds < 60) {
            $seconds = self::movingSeconds($imported);
        }
        if ($seconds >= 60) {
            $figures[] = ['label' => 'Durée', 'value' => sprintf('%d min', (int) round($seconds / 60))];
        }

        return $figures;
    }

    /**
     * @return list<RecapLine>
     */
    private function loggedLines(ScheduledWorkout $session): array
    {
        $entries = $this->comparator->compare($session);

        // « Hors programme » ne dit quelque chose que si le reste était prévu :
        // sur une séance libre, chaque ligne le répéterait.
        $offPlan = [] !== array_filter($entries, static fn (array $entry): bool => LogDeviation::UNPLANNED !== $entry['status']);

        $lines = [];
        foreach ($entries as $entry) {
            $logged = $entry['logged'];
            $muted = null === $logged || $logged->isSkipped();
            $planned = $entry['planned']['values'] ?? '';

            $lines[] = [
                'exercise' => $entry['exercise'],
                'name' => $entry['name'],
                'value' => match (true) {
                    null === $logged => 'pas fait',
                    $logged->isSkipped() => 'sauté',
                    default => $this->summary->line($logged),
                },
                'note' => match (true) {
                    $muted => null,
                    $entry['replaced'] => 'remplace l\'exercice prévu',
                    LogDeviation::UNPLANNED === $entry['status'] && $offPlan => 'hors programme',
                    \in_array($entry['status'], [LogDeviation::LIGHTENED, LogDeviation::EXCEEDED], true) && '' !== $planned => 'prévu '.$planned,
                    default => null,
                },
                'muted' => $muted,
            ];
        }

        return $lines;
    }

    /**
     * @param list<ImportedActivity> $imported
     *
     * @return list<RecapFigure>
     */
    private function importedFigures(array $imported): array
    {
        $meters = array_sum(array_map(static fn (ImportedActivity $a): int => $a->getDistanceMeters() ?? 0, $imported));
        $seconds = self::movingSeconds($imported);

        $figures = [];
        if ($meters > 0) {
            $figures[] = ['label' => 'Distance', 'value' => $this->units->distance($meters)];
        }
        // Une allure n'a de sens que sur UNE activité : la moyenne d'un footing
        // et d'une sortie vélo n'est l'allure de personne.
        $pace = 1 === \count($imported) ? $imported[0]->getPaceSecondsPerKm() : null;
        if (null !== $pace && $meters > 0) {
            $unit = PaceUnit::forActivity($imported[0]->getActivity());
            $figures[] = [
                'label' => ActivityType::CYCLING === $imported[0]->getActivity() ? 'Vitesse' : 'Allure',
                'value' => $this->units->pace($pace, $unit),
            ];
        }
        if ($seconds > 0) {
            $figures[] = ['label' => 'Durée', 'value' => $this->units->duration($seconds)];
        }

        return $figures;
    }

    /**
     * @param list<ImportedActivity> $imported
     *
     * @return list<RecapLine>
     */
    private function importedLines(ScheduledWorkout $session, array $imported): array
    {
        $lines = [];
        $add = static function (string $name, ?string $value) use (&$lines): void {
            if (null !== $value) {
                $lines[] = ['exercise' => null, 'name' => $name, 'value' => $value, 'note' => null, 'muted' => false];
            }
        };

        foreach ($this->presenter->comparison($session->getWorkout(), $imported) as $row) {
            $add('Distance prévue', $row['plannedDistance']);
            $add('Durée prévue', $row['plannedDuration']);
        }
        if (1 === \count($imported)) {
            $heartRate = $imported[0]->getAverageHeartRate();
            $climb = $imported[0]->getElevationGainMeters();
            $add('FC moyenne', null === $heartRate ? null : $heartRate.' bpm');
            $add('Dénivelé', null === $climb || $climb <= 0 ? null : $climb.' m');
        }

        return $lines;
    }

    /** @param list<ImportedActivity> $imported */
    private static function movingSeconds(array $imported): int
    {
        return array_sum(array_map(static fn (ImportedActivity $a): int => $a->getMovingSeconds() ?? 0, $imported));
    }
}
