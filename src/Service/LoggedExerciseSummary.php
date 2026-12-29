<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;

/**
 * Un exercice réalisé, en une ligne. Même phrase dans le flux d'amis et sur les
 * cartes « Dernières séances » de la fiche athlète.
 */
final readonly class LoggedExerciseSummary
{
    public function __construct(private UnitFormatter $units)
    {
    }

    /**
     * Ce qui a été fait, en une ligne : « 4 × 6 · 92,5 kg », « 3 × 8 · PDC »,
     * « 2 × 45 s », ou « 4 séries · jusqu'à 92,5 kg » quand les séries
     * diffèrent. Lu sur les séries de TRAVAIL chiffrées, la définition du volume
     * (`LoggedSet::countsAsWorking()`) ; un exercice qui n'a que de
     * l'échauffement ou des séries sans valeur dit seulement son nombre de séries.
     */
    public function line(LoggedExercise $logged): string
    {
        $sets = array_values(array_filter(
            $logged->getLoggedSets()->toArray(),
            static fn (LoggedSet $set): bool => $set->countsAsWorking(),
        ));

        if ([] === $sets) {
            $count = $logged->getLoggedSets()->count();

            return sprintf('%d série%s', $count, $count > 1 ? 's' : '');
        }

        $count = \count($sets);
        $reps = array_filter(array_map(static fn (LoggedSet $s): int => $s->getReps() ?? 0, $sets));
        $durations = array_filter(array_map(static fn (LoggedSet $s): int => $s->getDurationSeconds() ?? 0, $sets));
        $weights = array_map(static fn (LoggedSet $s): float => $s->getWeightKg() ?? 0.0, $sets);
        $hasReps = [] !== $reps;

        // Des séries inégales se lisent en fourchette (« 4 × 9-12 »), pas en
        // simple compte : on voit ce qui a été fait sans détailler chaque série.
        if ($hasReps) {
            $low = min($reps);
            $high = max($reps);
            $head = $low === $high ? sprintf('%d × %d', $count, $low) : sprintf('%d × %d-%d', $count, $low, $high);
        } elseif ([] === $durations) {
            $head = sprintf('%d séries', $count);
        } else {
            $low = min($durations);
            $high = max($durations);
            $head = match (true) {
                $low === $high => sprintf('%d × %s', $count, $this->seconds($low)),
                $high < 60 => sprintf('%d × %d-%d s', $count, $low, $high),
                default => sprintf('%d × %s-%s', $count, $this->seconds($low), $this->seconds($high)),
            };
        }

        $top = max($weights);
        if ($top <= 0) {
            return $hasReps ? $head.' · PDC' : $head;
        }

        return 1 === \count(array_unique(array_map('strval', $weights)))
            ? $head.' · '.$this->units->weight($top)
            : $head.' · jusqu\'à '.$this->units->weight($top);
    }

    private function seconds(int $seconds): string
    {
        return $seconds < 60 ? $seconds.' s' : $this->units->duration($seconds);
    }
}
