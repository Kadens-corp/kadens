<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\Badge;
use App\Service\Badge\Fact\BadgeFacts;
use App\Service\Badge\Rule\Params;

/**
 * La valeur d'une personne pour un titre (#145) : sa meilleure, depuis le
 * lancement, sur la mesure du titre (`metric`). Valeurs **absolues** ; en
 * reps pour les exos au poids du corps. Rattaché à des `refKeys` de la
 * bibliothèque globale, jamais à un nom : les exos perso n'entrent pas.
 *
 * - `set_load`, `set_reps`, `set_hold` (`refKeys`) : la meilleure série (charge,
 *   répétitions sans charge, secondes tenues) ;
 * - `session_tonnage`, `session_exercises`, `session_live_time` : la meilleure
 *   séance (tonnage, exos différents, durée suivie arrêtée à la dernière série) ;
 * - `activity_distance`, `activity_elevation` : la meilleure sortie ;
 * - `month_sessions` : les séances du mois en cours, remis en jeu chaque mois.
 *
 * À valeur égale, le premier arrivé garde le titre : `at` dit quand la valeur
 * a été atteinte.
 */
final class TitleMetric
{
    /** @return array{value: float, at: \DateTimeImmutable, proof: list<string>}|null */
    public static function best(Badge $badge, BadgeFacts $facts): ?array
    {
        $params = new Params($badge->getParams());
        $refKeys = $params->strings('refKeys');
        $best = null;

        $offer = static function (float $value, \DateTimeImmutable $at, string $proof) use (&$best): void {
            if ($value <= 0) {
                return;
            }
            if (null === $best || $value > $best['value'] + 1e-9) {
                $best = ['value' => $value, 'at' => $at, 'proof' => [$proof]];
            }
        };

        switch ($params->string('metric')) {
            case 'set_load':
            case 'set_reps':
            case 'set_hold':
                foreach ($facts->sessions as $session) {
                    foreach ($session->sets as $set) {
                        if (!$set->isOneOf($refKeys)) {
                            continue;
                        }
                        $value = match ($params->string('metric')) {
                            'set_load' => $set->isLoaded() ? (float) $set->weightKg : 0.0,
                            'set_reps' => ($set->weightKg ?? 0) > 0 ? 0.0 : (float) ($set->reps ?? 0),
                            default => (float) ($set->durationSeconds ?? 0),
                        };
                        $offer($value, $session->at, $session->proof());
                    }
                }
                break;

            case 'session_tonnage':
                foreach ($facts->sessions as $session) {
                    $offer($session->tonnageKg(), $session->at, $session->proof());
                }
                break;

            case 'session_exercises':
                foreach ($facts->sessions as $session) {
                    $offer((float) \count($session->distinctExerciseIds()), $session->at, $session->proof());
                }
                break;

            case 'session_live_time':
                foreach ($facts->sessions as $session) {
                    $offer((float) ($session->liveSeconds ?? 0), $session->at, $session->proof());
                }
                break;

            case 'activity_distance':
            case 'activity_elevation':
                foreach ($facts->activities as $activity) {
                    $value = 'activity_distance' === $params->string('metric') ? $activity->distanceMeters : $activity->elevationMeters;
                    $offer((float) ($value ?? 0), $activity->moment, $activity->proof());
                }
                break;

            case 'month_sessions':
                $month = $facts->now->format('Y-m');
                $count = 0;
                $proof = [];
                foreach ($facts->sessions as $session) {
                    if ($session->at->format('Y-m') !== $month || !$session->isStrength()) {
                        continue;
                    }
                    ++$count;
                    $proof[] = $session->proof();
                    $best = ['value' => (float) $count, 'at' => $session->at, 'proof' => $proof];
                }
                break;
        }

        return $best;
    }

    /** Le titre se remet en jeu à chaque début de mois. */
    public static function resetsMonthly(Badge $badge): bool
    {
        return 'month_sessions' === (new Params($badge->getParams()))->string('metric');
    }
}
