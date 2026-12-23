<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Les cartes du KondenC (#142), dans l'ordre du récit.
 */
enum KondencCard: string
{
    case OPENING = 'opening';
    case SESSIONS = 'sessions';
    case HOURS = 'hours';
    case REGULARITY = 'regularity';
    case TONNAGE = 'tonnage';
    case ENDURANCE = 'endurance';
    case BODY = 'body';
    case EXERCISE = 'exercise';
    case FEATS = 'feats';
    case RECORD_SESSIONS = 'record_sessions';
    case FEELING = 'feeling';
    case PLANNED = 'planned';
    case DARK_SIDE = 'dark_side';
    case BADGES = 'badges';
    case PROFILE = 'profile';
    case RECAP = 'recap';
}
