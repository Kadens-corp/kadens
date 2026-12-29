<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Exercise;
use App\Entity\User;
use App\Enum\BodySide;
use App\Enum\BodySilhouette;

/**
 * La silhouette de la fiche d'un exercice : les zones qu'il déclare, peintes sur
 * le même dessin que le volume d'une séance (`components/_body_map.html.twig`).
 *
 * Pas de règle propre : les zones passent par `BodyLoad`, comme si l'exercice
 * était une séance d'une série (`AreaSets`) : le principal prend la teinte
 * pleine, le secondaire celle du dessous. Le corps entier n'y est pas peint (il
 * allumerait tout), et la correspondance zone → muscle reste celle du jumeau
 * mobile.
 *
 * La silhouette suit **celui qui regarde**, comme partout (c'est un réglage
 * d'affichage, cf. `VolumePanel`) : un coach sur la fiche de son athlète voit la
 * sienne.
 *
 * @phpstan-type ExerciseBodyMapData array{plates: list<array<string, mixed>>, levels: array<string, int>}
 */
final class ExerciseBodyMap
{
    public function __construct(
        private readonly AreaSets $areaSets,
        private readonly BodyLoad $bodyLoad,
        private readonly BodyPlates $bodyPlates,
    ) {
    }

    /**
     * null quand il n'y a rien à peindre : un exercice sans zone, ou « corps
     * entier » seul. Deux silhouettes grises n'apprendraient rien que les
     * étiquettes de zones ne disent déjà.
     *
     * @return ExerciseBodyMapData|null
     */
    public function for(Exercise $exercise, ?User $viewer): ?array
    {
        $levels = $this->bodyLoad->for($this->areaSets->weights($exercise))['levels'];
        if ([] === $levels) {
            return null;
        }

        $silhouette = $viewer?->getBodySilhouette() ?? BodySilhouette::MALE;

        return [
            'plates' => [
                $this->bodyPlates->plate($silhouette, BodySide::FRONT),
                $this->bodyPlates->plate($silhouette, BodySide::BACK),
            ],
            'levels' => $levels,
        ];
    }
}
