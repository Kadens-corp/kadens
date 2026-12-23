<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * La famille d'un badge (#145) : elle dit qui peut l'avoir et donne sa
 * silhouette (bannière, médaille à ruban, écusson brodé, tampon daté). Le
 * dessin, lui, change d'un badge à l'autre.
 */
enum BadgeFamily: string
{
    /** Un seul détenteur à la fois dans une ligue, il change de main. */
    case TITLE = 'title';
    /** Un badge à niveaux, ouvert à tous : bronze, argent, or, légende. */
    case TIER = 'tier';
    /** Une séance à une date ou une heure. */
    case EVENT = 'event';
    /** Gagné une fois, daté du jour du gain. */
    case FEAT = 'feat';

    public function getLabel(): string
    {
        return match ($this) {
            self::TITLE => 'Titre',
            self::TIER => 'Palier',
            self::EVENT => 'Événement',
            self::FEAT => 'Exploit',
        };
    }

    public function isPersonal(): bool
    {
        return self::TITLE !== $this;
    }
}
