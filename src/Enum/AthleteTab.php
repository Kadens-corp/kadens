<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Onglet affiché par la fiche d'un athlète suivi, `/coach/athlete/{id}` (`?tab=`).
 *
 * La fiche était une page de 5 600 px qui commençait par les formulaires et
 * finissait par ce qu'on vient y lire. Le suivi (ce qu'il a fait, sa semaine, la
 * suite) est désormais l'onglet par défaut ; programmer, la fiche et les
 * statistiques ont chacun le leur.
 *
 * Des liens et non un contrôleur `tabs`, comme `ProfileTab` : chaque onglet a
 * son URL et se lit sans JS. À la différence du profil, un onglet ne calcule que
 * ce qu'il montre : la fiche se rouvre souvent, et le suivi n'a que faire des
 * statistiques depuis le début.
 */
enum AthleteTab: string
{
    case OVERVIEW = 'overview';
    case PROGRAM = 'program';
    case SHEET = 'sheet';
    case STATS = 'stats';

    public function getLabel(): string
    {
        return match ($this) {
            self::OVERVIEW => 'Suivi',
            self::PROGRAM => 'Programmation',
            self::SHEET => 'Fiche',
            self::STATS => 'Stats',
        };
    }

    /** Une valeur inconnue retombe sur le suivi, comme `ProfileTab::resolve()`. */
    public static function resolve(string $raw): self
    {
        return self::tryFrom($raw) ?? self::OVERVIEW;
    }
}
