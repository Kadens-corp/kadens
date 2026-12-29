# Statistiques et journal

Règle résumée dans `CLAUDE.md` §3. Ce document porte le détail et les invariants
à ne pas casser.

**Statistiques : chaque chiffre vient de la source qui fait autorité sur lui.**
`TrainingStats` est le moteur unique (fenêtre de temps = `StatsPeriod`), et
`ProfileStats` n'en est que le résumé « depuis le début » — le profil et
`/profile/stats` ne peuvent donc pas afficher deux tonnages différents. La
**salle** se lit sur le RÉALISÉ (`LoggedSet`) : tonnage, séries, régions,
records. L'**endurance** se lit sur le RÉEL IMPORTÉ quand une activité est
rattachée à la séance faite (par activité, distance et durée ensemble), sur son
PRESCRIT sinon — sans activité, le prescrit est la seule trace.

L'**observance** se lit sur le statut. Corollaire à ne pas « corriger » : une
séance cochée faite sans réalisé compte en assiduité et ne porte aucun tonnage ;
le combler avec le prescrit ferait passer une intention pour un fait.

## Coût

Contrainte de coût qui va avec : hors de cette unique passe hydratante
d'endurance (bornée, le réel importé s'y greffe par une lecture scalaire, une
ligne par sortie), tout passe par des agrégats scalaires — sans quoi « depuis le
début » remonterait l'historique entier à chaque affichage.

## Parcourir n'est pas agréger

**Parcourir n'est pas agréger** : `TrainingLog` (journal, `/profile/log` et son
jumeau coach) liste les séances consignées une à une, en trois requêtes
d'agrégat — c'est le pendant SQL de `LogMetrics`, dont il doit dire d'une même
séance exactement la même chose (test croisé). Une liste qui hydraterait le
réalisé pour le sommer en PHP ne tient que bornée à dix lignes.

## Ce qui entre dans le volume de salle

**Ce qui entre dans le volume de salle est défini une fois**, par
`LoggedSet::countsAsWorking()`, son pendant SQL
`LoggedSetRepository::measured()` et son pendant mobile `isMeasured()`
(`kadens-mobile/src/session/summary.ts`) — trois écritures d'une seule règle,
elles bougent ensemble : type de travail (échauffement exclu) **et** série
chiffrée — au moins une répétition ou au moins une seconde. Une série cochée
sans valeur (« ? ») a eu lieu mais ne mesure rien ; la charge seule ne la sauve
pas (140 kg × 0 rep n'est pas un record).

## Ce qu'une série vaut pour chaque muscle (#151)

**1 pour chaque muscle principal, 0,5 pour chaque secondaire.** Avant, une série
valait 1 partout : quatre séries de développé couché donnaient autant de travail
aux triceps qu'aux pectoraux.

- `AreaSets` en est **la seule écriture côté site**. `WorkoutMetrics` (prescrit),
  `LogMetrics`, `LastSevenDays`, `TrainingStats` (réalisé), `TrainingHistory` et
  `ExerciseBodyMap` passent par lui. Deux jumeaux hors du dépôt :
  `tallyBodyLoad()` (`kadens-mobile`) et `muscleSets()` (`kadens-android`).
- Un exercice dont les rôles n'ont jamais été précisés compte 1 partout : c'est
  la règle de `Exercise::getPrimaryAreas()`.
- **Les séries faites ne changent pas.** `workingSets` et `totalSets` restent des
  entiers ; seules les séries **attribuées** à un muscle ou une région portent des
  demies. Elles s'affichent par `|sets` et `|set_count`.
- `TrainingHistory` crédite un **groupe** une seule fois par exercice, au poids de
  son muscle le plus sollicité.
- Les badges n'en dépendent pas : « Corps complet » (`WeekCoverageRule`) regarde
  les zones touchées, principales ou secondaires, pas leur nombre de séries.
- Rien n'est stocké : l'historique entier se relit avec la règle du jour. Changer
  un poids ou le rôle d'un muscle change donc aussi les anciennes statistiques.

## La série cochée sans valeur

Frontière assumée, des deux côtés : `LogComparator` et son pendant mobile
`exerciseOutcome()` la comptent quand même, parce qu'ils comparent ce qui a été
fait à ce qui était prévu, et l'en retirer ferait passer une séance tenue pour
« allégée ». À l'écran de clôture, elle se dit en légende (« + 1 sans valeur »),
comme l'échauffement : hors du chiffre, mais jamais escamotée.
