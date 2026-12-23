<?php

declare(strict_types=1);

namespace App\Service\Badge\Rule;

use App\Entity\Badge;
use App\Service\Badge\Fact\BadgeFacts;

/**
 * Une règle à seuils qui sait dire où l'on en est (#145) : la jauge vers le
 * niveau suivant, à l'écran de déblocage et sur le profil.
 */
interface ProgressRule
{
    /** La valeur courante de la mesure, dans l'unité des seuils. */
    public function progress(Badge $badge, BadgeFacts $facts): float;
}
