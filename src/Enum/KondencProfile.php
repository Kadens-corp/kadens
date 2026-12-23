<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Les profils du KondenC (#142). À égalité, l'ordre de déclaration tranche : les
 * traits les plus rares d'abord.
 */
enum KondencProfile: string
{
    case TANK = 'tank';
    case ICE_CREAM = 'ice_cream';
    case T_REX = 't_rex';
    case FREE_ELECTRON = 'free_electron';
    case CONCIERGE = 'concierge';
    case HURRIED = 'hurried';
    case RELENTLESS = 'relentless';
    case FAITHFUL = 'faithful';
    case JACK_OF_ALL = 'jack_of_all';
    case HYBRID = 'hybrid';
    case DIESEL = 'diesel';
    case SWITCH = 'switch';
    case METRONOME = 'metronome';
    /** Aucun trait ne ressort : le repli, jamais en concurrence. */
    case SWISS_KNIFE = 'swiss_knife';

    /** Quelques noms s'accordent ; sans sexe renseigné, le masculin. */
    public function getLabel(?Sex $sex = null): string
    {
        $feminine = Sex::FEMALE === $sex;

        return match ($this) {
            self::TANK => 'Le Tank',
            self::ICE_CREAM => 'Le Cornet de glace',
            self::T_REX => 'Le T-Rex',
            self::FREE_ELECTRON => 'L\'Électron libre',
            self::CONCIERGE => $feminine ? 'La Concierge' : 'Le Concierge',
            self::HURRIED => $feminine ? 'La Pressée' : 'Le Pressé',
            self::RELENTLESS => $feminine ? 'L\'Acharnée' : 'L\'Acharné',
            self::FAITHFUL => $feminine ? 'La Fidèle' : 'Le Fidèle',
            self::JACK_OF_ALL => 'Le Touche-à-tout',
            self::HYBRID => 'L\'Athlète hybride',
            self::DIESEL => 'Le Diesel',
            self::SWITCH => 'L\'Interrupteur',
            self::METRONOME => 'Le Métronome',
            self::SWISS_KNIFE => 'Le Couteau suisse',
        };
    }
}
