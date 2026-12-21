<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Les types de règles des badges (#145). Les dépôts sont publics : le code dit
 * **comment** on détecte, jamais **quel** badge existe. Chaque badge est une
 * ligne en base qui choisit un type et lui passe ses paramètres (`Badge.params`),
 * si bien qu'un badge secret ne laisse rien dans le dépôt, ni sa ligne ni son
 * dessin. Un badge qui ne rentre dans aucun type demande un nouveau cas ici :
 * le type devient public, ses paramètres non.
 *
 * Le détail des paramètres de chaque type : `docs/feature-badges.md`.
 */
enum BadgeRule: string
{
    /** Cumul d'une mesure (séances, tonnage, reps, km...) jusqu'à des seuils. */
    case MEASURE = 'measure';
    /** Meilleure valeur atteinte d'une mesure qui ne se cumule pas (série de semaines, force relative, total). */
    case PEAK = 'peak';
    /** Une séance ou une sortie à un moment : date, jour spécial, heure. */
    case MOMENT = 'moment';
    /** Les années depuis l'inscription, le niveau compte les années. */
    case ANNIVERSARY = 'anniversary';
    /** Des records battus dans une même séance. */
    case RECORD = 'record';
    /** Une série de travail qui passe un seuil (charge, reps, poids de corps). */
    case SET = 'set';
    /** Une séance qui remplit une condition (ressenti, durée, tonnage). */
    case SESSION = 'session';
    /** Une sortie importée qui passe un seuil de distance. */
    case ACTIVITY = 'activity';
    /** Plusieurs séances ou sorties le même jour. */
    case SAME_DAY = 'same_day';
    /** Des jours d'affilée avec une séance. */
    case STREAK_DAYS = 'streak_days';
    /** Tout couvrir dans une semaine : les zones du corps, ou des sports. */
    case WEEK_COVERAGE = 'week_coverage';
    /** Une séance après une longue pause. */
    case COMEBACK = 'comeback';
    /** Un objectif clos comme atteint. */
    case GOAL = 'goal';
    /** Une séance copiée par un ami. */
    case COPIED = 'copied';
    /** La séance copiée d'un ami, faite le même jour que lui. */
    case TWIN = 'twin';
    /** Un tirage déterministe par séance. */
    case LUCKY = 'lucky';
    /** La même séance plusieurs fois de suite. */
    case REPEAT_WORKOUT = 'repeat_workout';
    /** Une page du site ouverte un jour donné. */
    case VISIT = 'visit';
    /** Tous les badges d'une liste. */
    case COLLECTION = 'collection';
    /** Un titre de ligue : la meilleure valeur d'une mesure parmi les membres. */
    case TITLE = 'title';
}
