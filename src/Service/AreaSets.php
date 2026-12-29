<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Exercise;

/**
 * Ce qu'une série vaut pour chaque muscle, et rien d'autre (#151).
 *
 * **La seule écriture de la règle côté site** : une série vaut 1 pour chaque
 * muscle principal de l'exercice et 0,5 pour chaque secondaire. Compter 1
 * partout donnait autant de travail aux triceps qu'aux pectoraux sur un
 * développé couché, et gonflait les bras, les épaules et les fessiers.
 *
 * Deux jumeaux hors de ce dépôt, qui bougent avec elle : `tallyBodyLoad()`
 * (`kadens-mobile/src/session/areas.ts`) et `muscleSets()`
 * (`kadens-android/.../model/Load.kt`).
 *
 * Le total attribué n'est donc pas un nombre de séries faites : c'est le
 * dénominateur des parts (`RegionBreakdown`, `BodyLoad`), et rien de plus.
 * `workingSets` / `totalSets` restent des entiers, comptés ailleurs.
 *
 * Le périmètre (échauffement, exercice sauté, série sans valeur, activité) est
 * l'affaire de l'appelant : on ne reçoit ici que des séries qui comptent.
 */
final class AreaSets
{
    public const float PRIMARY = 1.0;
    public const float SECONDARY = 0.5;

    /**
     * Le poids d'une série de cet exercice, zone par zone, dans l'ordre de
     * `targetAreas`. Vide sans exercice (supprimé depuis) ou sans zone.
     *
     * @return array<string, float> indexé par valeur de TargetArea
     */
    public function weights(?Exercise $exercise): array
    {
        $primary = $exercise?->getPrimaryAreas() ?? [];

        $weights = [];
        foreach ($exercise?->getTargetAreas() ?? [] as $area) {
            $weights[$area->value] = \in_array($area, $primary, true) ? self::PRIMARY : self::SECONDARY;
        }

        return $weights;
    }

    /**
     * La ventilation de séries déjà comptées par exercice.
     *
     * `unmappedSets` : les séries qu'aucune zone ne reçoit, entières. Dites à
     * part plutôt que perdues, sinon une carte vide sur une séance pleine
     * resterait inexpliquée.
     *
     * @param iterable<array{Exercise|null, int}> $entries
     *
     * @return array{setsByArea: array<string, float>, unmappedSets: int}
     */
    public function tally(iterable $entries): array
    {
        $setsByArea = [];
        $unmapped = 0;

        foreach ($entries as [$exercise, $sets]) {
            if ($sets <= 0) {
                continue;
            }

            $weights = $this->weights($exercise);
            if ([] === $weights) {
                $unmapped += $sets;
            }

            foreach ($weights as $area => $weight) {
                $setsByArea[$area] = ($setsByArea[$area] ?? 0.0) + $sets * $weight;
            }
        }

        return ['setsByArea' => $setsByArea, 'unmappedSets' => $unmapped];
    }
}
