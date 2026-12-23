<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Service\Badge\Fact\BadgeFacts;

/**
 * Les records battus, séance par séance (#145).
 *
 * **Un record doit battre une valeur précédente** : la toute première série
 * d'un exo n'en est pas un. La valeur à battre part des meilleures valeurs
 * d'avant le lancement, puis avance série après série. Trois mesures, comme
 * les records du profil (`AthleteRecords`) : la charge d'une série chargée, les
 * répétitions d'une série sans charge, la durée d'une série tenue. Rien n'est
 * estimé, un 5 × 120 reste un 120.
 */
final class RecordDetector
{
    /**
     * Pour chaque séance (par id), les exercices où elle bat un record.
     *
     * @return array<int, list<int>>
     */
    public static function bySession(BadgeFacts $facts): array
    {
        $bests = $facts->priorBests;
        $records = [];

        foreach ($facts->sessions as $session) {
            $beaten = [];
            foreach ($session->sets as $set) {
                $id = $set->exerciseId;
                if (null === $id) {
                    continue;
                }

                $best = $bests[$id] ?? ['load' => 0.0, 'reps' => 0, 'hold' => 0];

                if ($set->isLoaded()) {
                    if ($best['load'] > 0 && (float) $set->weightKg > $best['load']) {
                        $beaten[$id] = true;
                    }
                    $best['load'] = max($best['load'], (float) $set->weightKg);
                } elseif (($set->reps ?? 0) > 0) {
                    if ($best['reps'] > 0 && (int) $set->reps > $best['reps']) {
                        $beaten[$id] = true;
                    }
                    $best['reps'] = max($best['reps'], (int) $set->reps);
                } elseif (($set->durationSeconds ?? 0) > 0) {
                    if ($best['hold'] > 0 && (int) $set->durationSeconds > $best['hold']) {
                        $beaten[$id] = true;
                    }
                    $best['hold'] = max($best['hold'], (int) $set->durationSeconds);
                }

                $bests[$id] = $best;
            }

            if ([] !== $beaten) {
                $records[$session->id] = array_keys($beaten);
            }
        }

        return $records;
    }
}
