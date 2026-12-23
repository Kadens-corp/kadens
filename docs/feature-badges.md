# Badges (#145)

Un système de badges permanent, visible sur le profil, livré avant le KondenC
(#142) qui affichera les badges gagnés dans l'année. Cadrage complet dans
l'issue ; maquette : canvas Claude Design « KondenC, maquette » (planches
« Badges validés », « Badges · profil », « Badges · déblocage »). Catalogue :
Google Sheet « Kadens · Catalogue des badges » (accès restreint, il contient les
secrets).

## Ce qui a été tranché

- **La règle en code, le badge en base, le dessin à part.** Les dépôts sont
  publics : le code ne porte que des **types de règles** génériques
  (`BadgeRule`), chaque badge est une ligne (`Badge` : clé, famille, type,
  paramètres, seuils, drapeau secret). Le code dit comment on détecte, jamais
  quel badge existe.
- **Pas de rétroactivité** (choix des membres de Kadens, il remplace l'issue) :
  seul ce qui est fait depuis `APP_BADGES_LAUNCH` compte, tout le monde repart
  de zéro. Deux repères d'avant servent sans rien faire gagner : les meilleures
  valeurs par exercice (un record doit battre une valeur précédente) et la
  dernière séance (« Le retour »). Lancement vide = badges éteints (pas
  d'onglet, aucun calcul).
- **Le serveur décide, seul, et tout est recalculé.** `BadgeAwarder` relit le
  réalisé depuis le lancement et rejoue toutes les règles à chaque évaluation ;
  la table se conforme au résultat. C'est ce qui rend vraie la règle « un badge
  reste gagné tant que sa preuve existe » sans logique de révocation à part :
  une preuve disparue pose `revokedAt` (jamais de suppression), un niveau de
  palier tombe, un titre change de main. Les règles sont **pures**
  (`Service/Badge/Rule/*`), testées sans base sur des faits écrits à la main.
- **Une seule porte d'entrée** : `BadgeTriggerListener` note au flush le
  propriétaire de tout ce qui peut faire gagner ou perdre un badge (séance et
  réalisé, sortie importée, objectif, copie d'un ami, ligue, profil) et
  recalcule avant d'envoyer la réponse (ou en fin de commande). Un badge ne fait
  jamais échouer une requête : l'erreur se journalise, le cron rattrape.
  `PUT /api/schedule/{uuid}` recalcule sur place pour rendre les badges gagnés.
- **La séance qualifiante est écrite une fois** (`QualifyingSession`) : faite,
  et 20 min actives en direct, ou 5 séries de travail, ou une sortie rattachée
  de 20 min. Le KondenC compte toute séance faite.
- **Durée active, pas durée brute** (`LiveDuration`) : écarts entre le début et
  chaque série, chacun plafonné à 30 min (4 h sans série datée). Une séance
  oubliée ouverte cinq jours ne vaut pas 118 heures (le cas s'est vu en dev) :
  c'est le contre d'Increvable et d'Heures de vol.
- **Heure de Paris, début réel.** Les badges à date ou à heure se jugent sur
  `startedAt`, sinon la première série datée, sinon le départ d'une sortie
  rattachée ; jamais sur la date prévue. Sans heure connue, pas de badge de
  moment. Les instants se stockent en UTC, comme partout.
- **Seule la partie « Entraînement » compte** : `LoggedExercise.blockRole`,
  figé à la pose du lien au programme (il survit au `SET NULL`), échauffement et
  retour au calme exclus, exercice hors bloc = entraînement. Les records du
  profil (`AthleteRecords`) ne changent pas.
- **Une ligne par badge, par personne et par niveau** (`BadgeAward`) : un palier
  au niveau 3 a trois lignes, chacune sa date. Le badge d'anniversaire suit la
  même forme, le niveau compte les années.
- **Titres dans une ligue** (`League`, `LeagueMembership`, `TitleReign`) : un
  détenteur par ligue, le premier arrivé à valeur égale, actifs à partir de
  trois membres, nom du détenteur affiché. Le règne s'arrête au record qui l'a
  battu (ou maintenant sur une révocation ou un départ) et reste en trace
  « Ancien ». Le titre du mois se libère au premier du mois. v1 : une seule
  ligue, « Kadens Bêta », créée par la migration, membres par
  `app:league:member`.
- **Un secret ne quitte jamais le serveur avant déblocage** : ni sa ligne ni
  son dessin dans le dépôt, ni son nom dans le HTML (pas de classe `hidden`), ni
  dans l'API. Le profil montre un cachet de cire générique par secret restant
  (`data/badges/art/_seal.svg`, qui ne dit rien).
- **Ce qu'on voit avant le badge** (`BadgeArtwork::before`) : la médaille du
  niveau d'avant, qui se retourne (`upgrade`), ou le cachet d'un secret, qui se
  fend (`seal`). La couture d'un écusson en fait le tour, la valeur qu'un titre
  vient de battre se raye (`beaten`, `TitleReignRepository::beatenBy`).
- **Célébrer une fois** : `celebratedAt`. Rendu au mobile dans la réponse du
  `PUT` = célébré, l'écran web ne le rejoue pas ; montré sur le web
  (« Continuer ») = ne revient plus. Un palier qui saute deux niveaux d'un coup
  ne se fête qu'au plus haut.
- **Le profil montre aussi ce qui reste à gagner** : les badges publics pas
  encore gagnés, grisés, par famille, avec la jauge d'un palier. Chaque badge
  (et chaque titre) s'ouvre en grand dans une modale unique (`badge-detail`) :
  dessin, description, niveaux datés, progression. La fiche est rangée dans un
  `<template>` et le dessin recopié depuis la carte, pour ne pas poser chaque
  SVG deux fois. Les secrets, eux, restent des cachets sans fiche.
- **Couleurs propres aux badges** (`--color-badge-*`) : exception assumée au
  rouge unique, bornée aux badges et à leur écran.

## Le catalogue

Deux dossiers, même forme (`catalogue.json` + `art/`) :

- `data/badges/` : les badges publics, dans le dépôt ;
- `var/badges/` : les secrets, **hors du dépôt**, hors du rsync, **à
  sauvegarder** avec les photos. Un badge de ce dossier est secret quoi que
  dise sa ligne.

`app:badges:import` synchronise la table sur la clé (comme
`app:import-exercises`), au déploiement et à la main. La clé ne change plus une
fois posée. Un badge absent des fichiers n'est pas supprimé (il est signalé) :
pour le retirer du jeu, `"active": false`.

Dessins : `<clé>.svg`, ou `<clé>-<niveau>.svg` pour un palier, posés **en ligne**
dans la page (les polices passent par `var(--font-*)`), `id` préfixés à chaque
pose. Deux champs se remplissent au rendu : `{{date}}` (la date du gain sur un
tampon d'exploit) et `{{level}}` (le chiffre de l'anniversaire).

## Les types de règles (`BadgeRule`) et leurs paramètres

| Type | Paramètres | Exemples |
|---|---|---|
| `measure` | `measure` : `sessions`, `tonnage`, `reps` + `refKeys`, `hold` + `refKeys`, `working_sets`, `distinct_exercises`, `live_time`, `distance` / `elevation` (+ `activities`), `plan_weeks`, `sessions_at` + `from` / `to` ; seuils `tiers` | Assidu, Costaud, Bornes, Coq, Plan tenu |
| `peak` | `measure` : `week_streak`, `relative_strength` + `refKeys`, `sum_of_bests` + `groups` ; seuils | Sans relâche, Force relative, Club des 1000 |
| `moment` | `date` (MM-JJ), `day` (`easter`, `friday_13`, `first_wednesday_june`, `full_moon`, `birthday`), `from` / `to` (HH:MM), `palindrome`, `activities` + `minDistanceM` | Jour de l'an, π, Nocturne |
| `anniversary` | aucun | Anniversaire |
| `record` | `minExercises`, `feeling` | Premier PR, Hat Trick |
| `set` | `refKeys`, `minReps`, `minWeightKg`, `minBodyweightRatio` | Club des 100, Dizaine |
| `session` | `feeling`, `liveMinutes`, `tonnageMultipleKg` | Grande forme |
| `activity` | `activities`, `minDistanceM` | 10 km, Marathon |
| `same_day` | `sessions`, ou `strength` + `activities` | Double, Hybride |
| `streak_days` | `days` | Sept sur sept |
| `week_coverage` | `of` : `areas`, ou `activities` + `activities` | Corps complet, Triathlète |
| `comeback` | `days` | Le retour |
| `goal`, `copied`, `twin` | aucun | Objectif atteint, Influenceur |
| `lucky` | `odds` (tirage HMAC de l'uuid de la séance par `APP_BADGES_SALT`, sans sel personne ne gagne) | |
| `repeat_workout` | `times` (même racine de lignée) | |
| `visit` | `page` (clé passée à `PageVisits::record()`), `date` (AAAA-MM-JJ, ou MM-JJ chaque année), tous deux obligatoires | |
| `collection` | `keys` : les clés des badges à réunir, liste figée (un badge ajouté plus tard ne retire rien) | |
| `title` | `metric` : `set_load` / `set_reps` / `set_hold` + `refKeys`, `session_tonnage`, `session_exercises`, `session_live_time`, `activity_distance`, `activity_elevation`, `month_sessions` | Squatteur, Abonné du mois |

Un badge qui ne rentre dans aucun type demande un nouveau cas de `BadgeRule` et
son évaluateur : le type devient public, ses paramètres non.

## Sur le mobile

`kadens-mobile` ne calcule aucune règle. Les badges gagnés arrivent dans la
réponse du `PUT` (§6.8) et vont dans une file locale (`badge_celebration`) que
l'écran de déblocage joue après la séance, jamais pendant (impact en
`expo-haptics`, sauf vibration coupée). La vitrine (`GET /api/badges`, §6.13)
est gardée en copie locale à chaque synchro, avec son `ETag`, et s'ouvre depuis
l'Historique. Les dessins passent par `prepareBadgeSvg` (polices, capitales),
`react-native-svg` ne lisant pas leurs styles CSS.

## Le nom tient sur une ligne

Un nom de badge ne passe jamais à la ligne, quelle que soit sa longueur : sa
largeur est mesurée et il rapetisse au besoin (`fit-line` sur le web,
`fitNameSize` et `adjustsFontSizeToFit` sur le mobile). Rien à régler en ajoutant
un badge, mais un nom de plus de 25 caractères devient petit dans la grille.

## Tester les badges (dev)

`/_dev/badges` (bouton « Tester tous les badges » de l'onglet Badges) rejoue
tout le catalogue, secrets compris, par le vrai écran de déblocage. Lu sur
disque, rien n'est écrit ; la route n'existe pas en prod. Le mobile a le même
écran (`dev-badges`).

## Mise en prod

1. `.env.local` : `APP_BADGES_LAUNCH=AAAA-MM-JJ` (le jour du lancement) et
   `APP_BADGES_SALT` (`php -r 'echo bin2hex(random_bytes(16));'`).
2. Déposer `var/badges/catalogue.json` et `var/badges/art/*.svg` (les secrets),
   puis `php bin/console app:badges:import`.
3. Membres de la ligue : `php bin/console app:league:member <email>`.
4. Manager Infomaniak : tâche quotidienne, `https`, `kadens.antoninpamart.fr`,
   chemin `cron/badges?token=<APP_CRON_SECRET>` (même secret que
   `/cron/intervals`).

Avec un lancement à venir, l'onglet Badges s'affiche déjà, tout en gris : rien ne
se gagne avant minuit, heure de Paris, le jour dit.

## Hors de cette livraison

- Choisir un badge à afficher dans le flux d'amis.
- `PageVisits::record()` n'est appelé que par le KondenC (page `kondenc`) : un badge
  de visite attend encore sa ligne au catalogue.
- Le back-office (révoquer à la main) : en SQL d'ici là, `revokedAt`.
