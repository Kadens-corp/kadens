# CLAUDE.md — Kadens

Guide de travail pour ce dépôt. À maintenir à jour à chaque évolution
structurante (décision d'archi, nouveau pattern, changement de design).

Deux références plus détaillées existent et priment sur ce fichier sur leur
périmètre :
- [`ROADMAP.md`](./ROADMAP.md) — vision, modèle de données complet, phases. **La
  référence produit/archi.**
- [`docs/design-system.md`](./docs/design-system.md) — identité visuelle et
  usage des tokens.

---

## 1. Le projet en une phrase

Webapp de **planification** d'entraînements sportifs (muscu, course/trail, vélo,
natation, mobilité). L'objectif est l'amont : bibliothèque d'exercices → séances
→ plans multi-semaines → calendrier daté → boucle prévu vs réalisé. **Pas de
saisie cardio** : le réalisé d'une sortie s'**importe** de la montre via
Intervals.icu ; celui de la muscu, lui, se logue série par série — cf. §3.

---

## 2. Stack

- **Symfony 8.1** full-stack, rendu serveur, PHP 8.4
- **Twig** (vues) + **Stimulus** (interactivité) + **Turbo** (navigation/updates
  partiels). Pas de SPA.
- **AssetMapper** (pas de Webpack Encore, pas de bundling). Conséquence : le
  service worker PWA (Phase 9) sera écrit **à la main**.
- **Symfony UX Icons** (`symfony/ux-icons`) pour les icônes, jeu **Lucide**
  (traits fins, cohérent « Carnet clair »). Icônes **figées en local** dans
  `assets/icons/lucide/` (`php bin/console ux:icons:import lucide:<nom>`) : pas de
  fetch réseau en prod/offline. Toute nouvelle icône doit être importée localement.
  Seule exception au jeu Lucide : les dessins propres à Kadens (bonhommes de
  forme), dans `assets/icons/kadens/` (`ux_icon('kadens:feeling-4')`), recopiés
  tels quels par le mobile. Détail : `docs/design-system.md` §7.
- **Doctrine ORM** + **MariaDB 10.4** (même version dev et prod).
- **`endroid/qr-code`** pour le QR d'appairage (KL-47), en **writer SVG** :
  aucune extension PHP requise (`ext-gd` ne sert qu'aux writers image), donc
  rien à demander au mutualisé, et le QR est dessiné côté serveur — pas de
  bibliothèque JavaScript dans l'importmap.
- **Docker** en dev uniquement. Prod = **hébergement mutualisé Infomaniak**
  (`kadens.antoninpamart.fr`), pas de conteneurs, pas de root.
- CI/CD GitHub Actions, déploiement manuel validé (rsync + migrations + cache).
- **PHPStan niveau 8** (extensions Symfony, Doctrine, PHPUnit), job CI bloquant
  pour le déploiement. Entités au format maker assumé
  (`allowNullablePropertyForRequiredField`) : un getter nullable sur colonne
  obligatoire se traite chez l'appelant, sauf s'il ne peut jamais rendre `null`
  (défaut ou constructeur), auquel cas on resserre le getter. En test, relire une
  entité passe par `FindsEntities::mustFind()`. Pas de baseline : rester à 0.
- **Intervals.icu** : la seule API tierce appelée en prod (import du réalisé
  cardio, clé d'API par utilisateur, chiffrée par `SecretBox` avec
  `APP_SECRET_BOX_KEY`). À ne pas confondre avec la règle « aucune IA ».
  Cadrage : [`docs/feature-activity-import.md`](./docs/feature-activity-import.md).

---

## 3. Règles d'architecture verrouillées (ne pas rediscuter en cours de route)

Détail complet dans `ROADMAP.md §1`. L'essentiel :

- **`Exercise` = définition réutilisable SANS paramètres** (nom, description,
  activité, zones, média). Jamais de séries/reps/charge/distance ici.
- **Bibliothèque globale vs perso** : `Exercise` sans `owner` (null) = biblio
  globale de l'app, visible par tous en lecture, éditable/supprimable uniquement
  par un `ROLE_ADMIN`. Elle s'alimente par l'import console **et** par
  `/exercise/new` : un `ROLE_ADMIN` qui crée un exercice le crée **global**
  (`owner = null`), jamais en perso — c'est ce qui donne son sens au rôle. Avec
  `owner` = perso, réservé à son propriétaire. Voir `ROADMAP.md §1.3`.
  **Exception coaching, en lecture seule** : `ExerciseVoter::VIEW` traverse une
  relation acceptée **dans les deux sens** (le coach lit les exercices perso de
  son athlète, l'athlète ceux de son coach). C'est la seule règle symétrique du
  projet, et elle existe parce que le compositeur croise les deux bibliothèques
  (`WorkoutController::libraryOwners()` = propriétaire de la séance + utilisateur
  courant) : ce qu'on pose dans une séance doit rester ouvrable par l'autre.
  `EDIT`/`DELETE` restent au propriétaire, et l'index `/exercise` reste scopé sur
  soi + la globale — lire n'est pas s'approprier.
- **Variantes = entrées distinctes, pas de champ `equipment`** : l'équipement,
  la prise, la posture sont dans le nom de l'exercice. Regroupement `family`
  différé, alternatives dérivées des `targetAreas`. Détail dans `ROADMAP.md §2.3`.
- **Les paramètres vivent sur `PrescribedExercise`** (le lien bloc↔exercice).
  C'est ce qui rend un exercice réutilisable avec des paramètres différents.
  **Extension (séries détaillées) :** un exercice de force peut, en option, éclater
  son compteur scalaire `sets`/`reps`/`weightKg` en une collection `PrescribedSet`
  (une ligne = une série, type `SetType` + valeurs propres). Le scalaire reste le
  défaut (mode simple) ; dès qu'il y a des `PrescribedSet`, ils **priment** (helpers
  dérivés `getWorkingSetCount`/`getTonnageKg`/`getTopWeightKg` sur `PrescribedExercise`,
  consommés par tous les services de calcul). L'échauffement (`SetType::WARMUP`) est
  exclu du volume de travail. Muscu uniquement (`SETS_REPS`/`SETS_TIME`).
  **Synchro des deux modes (`SetSynchronizer`)** : le scalaire `sets` et la
  collection décrivent la même chose, ils sont tenus d'accord **dans les deux sens**.
  Référence commune = le nombre de séries **de travail** (échauffement exclu, aligné
  sur `getWorkingSetCount()`). Toute mutation de la collection réécrit le scalaire ;
  modifier le scalaire en mode détaillé ajoute/retire des lignes `NORMAL` en fin (et
  ne touche jamais un échauffement). Conséquence : le champ « séries » reste **visible
  et éditable** en mode détaillé, et revenir au mode simple repart du nombre réellement
  décrit. Corollaire : les champs pilotés par la collection (`reps`/`weightKg`/
  `durationSeconds`) ne sont **pas déclarés** dans `PrescribedExerciseType` quand
  l'option `detailed` est vraie — les sauter dans le template ne suffit pas,
  `form_end()` appelle `form_rest()` et les re-rendrait.
- **Modèle d'exercice unique et flexible**, piloté par l'enum `PrescriptionType`
  (champs de valeurs nullable, seul le sous-ensemble pertinent est rempli). Pas
  d'héritage par activité.
- **Blocs avec `rounds` + `role`** (`BlockRole`: WARMUP/MAIN/COOLDOWN). Le bloc est
  une **section** de la séance : séance plate, tours d'un circuit complet,
  échauffement.
- **Le superset est une liaison DANS un bloc, pas un bloc.** Un bloc de deux
  exercices n'est pas un superset ; un superset, ce sont deux exercices **liés**
  à l'intérieur d'un bloc. Un bloc peut donc mélanger des exercices isolés et
  plusieurs groupes liés (A1/A2, puis B1/B2/B3). Porté par
  `PrescribedExercise.supersetGroup` (nullable), dont **`SupersetGrouper` est la
  seule autorité** : il tient deux invariants — membres **contigus** en position,
  groupe d'**au moins deux** membres — et les rétablit après chaque mutation
  (`normalize`, appelé par `linkToPrevious` / `detach` / `settleAfterMove`). Les
  numéros sont renumérotés 1..n, ils se comparent mais ne s'interprètent pas ; les
  libellés A1/A2 sont **dérivés** de l'ordre, jamais stockés. Le groupe ne porte
  **ni tours ni repos propres** (le nombre de tours est déjà dans le `sets` de
  chaque exercice, `Block.rounds` reste au bloc). **Seul le repos du dernier
  membre compte** (la pause avant de reprendre le premier) : celui des autres est
  masqué au compositeur, compté zéro par `WorkoutEstimator` et sorti à `0` par
  `PlanFlattener` (drapeau `chained`), mais gardé en base. `0` et non `null` : pour
  l'app mobile, `null` veut dire « repos par défaut des réglages », `0` « enchaîner ». Conséquences à ne pas casser :
  changer de bloc détache (le numéro n'a de sens que dans son bloc) ; déposer un
  exercice **strictement à l'intérieur** d'un groupe l'y fait entrer ; le DOM du
  compositeur reste **plat** (SortableJS ne trie que ses enfants directs), le
  groupe se dessine au rail de gauche, jamais par un conteneur.
- **Unités normalisées en base** : charges en **kg**, distances en **mètres**,
  durées en **secondes**. Jamais de texte mixte type « 5km ». Rend l'export Excel
  (Phase 8) trivial.
- **`PlanFlattener` = source unique de mise à plat.** Le rendu Twig ET l'export
  Excel le consomment. Ne jamais dupliquer cette logique dans un contrôleur.
- **Pages de consultation auto-suffisantes** : aucun AJAX post-chargement. C'est
  la condition du cache offline (Phase 9).
- **Template vs instance datée** : `PlanTemplate` (sans dates) ≠ `ScheduledWorkout`
  (daté). `ScheduledWorkout.workout` est une **référence vivante**, mais la clé
  étrangère est en **`SET NULL`**, pas en `CASCADE` (voir la puce suivante).
- **Le réalisé se logue en muscu, s'importe en cardio (règle révisée le 13/09/2026).**
  Une séance de force écrit son réalisé série par série sur la **séance datée** ;
  une sortie course, vélo ou natation ne se saisit jamais : elle arrive de la
  montre par Intervals.icu (`ImportedActivity`) et se **rattache** à la séance
  datée, automatiquement s'il n'y a qu'une candidate, à la main sinon (attribut
  `LOG`, propriétaire seul). Sans activité, le `ScheduledStatus` reste sa seule
  trace. Invariants : [`docs/feature-activity-import.md`](./docs/feature-activity-import.md). Cadrage
  complet, principes et invariants à ne pas casser :
  [`docs/feature-live-tracking.md`](./docs/feature-live-tracking.md) §0.2-0.3.
- **Statistiques : chaque chiffre vient de la source qui fait autorité sur lui.**
  `TrainingStats` est le moteur unique (fenêtre de temps = `StatsPeriod`), et
  `ProfileStats` n'en est que le résumé « depuis le début » — le profil et
  `/profile/stats` ne peuvent donc pas afficher deux tonnages différents. La
  **salle** se lit sur le RÉALISÉ (`LoggedSet`) : tonnage, séries, régions,
  records. L'**endurance** se lit sur le RÉEL IMPORTÉ quand une activité est rattachée
  à la séance faite (par activité, distance et durée ensemble), sur son PRESCRIT
  sinon — sans activité, le prescrit est la seule trace.
  L'**observance** se lit sur le statut. Corollaire à ne pas « corriger » : une
  séance cochée faite sans réalisé compte en assiduité et ne porte aucun
  tonnage ; le combler avec le prescrit ferait passer une intention pour un
  fait. Contrainte de coût qui va avec : hors de cette unique passe hydratante
  d'endurance (bornée, le réel importé s'y greffe par une lecture scalaire, une
  ligne par sortie), tout passe par des agrégats scalaires — sans quoi
  « depuis le début » remonterait l'historique entier à chaque affichage.
  **Parcourir n'est pas agréger** : `TrainingLog` (journal, `/profile/log` et son
  jumeau coach) liste les séances consignées une à une, en trois requêtes
  d'agrégat — c'est le pendant SQL de `LogMetrics`, dont il doit dire d'une même
  séance exactement la même chose (test croisé). Une liste qui hydraterait le
  réalisé pour le sommer en PHP ne tient que bornée à dix lignes.
  **Ce qui entre dans le volume de salle est défini une fois**, par
  `LoggedSet::countsAsWorking()`, son pendant SQL `LoggedSetRepository::measured()`
  et son pendant mobile `isMeasured()` (`kadens-mobile/src/session/summary.ts`) —
  trois écritures d'une seule règle, elles bougent ensemble : type de travail
  (échauffement exclu) **et** série chiffrée — au moins une répétition ou au
  moins une seconde. Une série cochée
  sans valeur (« ? ») a eu lieu mais ne mesure rien ; la charge seule ne la sauve
  pas (140 kg × 0 rep n'est pas un record). Frontière assumée, des deux côtés :
  `LogComparator` et son pendant mobile `exerciseOutcome()` la comptent quand
  même, parce qu'ils comparent ce qui a été fait à ce qui était prévu, et l'en
  retirer ferait passer une séance tenue pour « allégée ». À l'écran de clôture,
  elle se dit en légende (« + 1 sans valeur »), comme l'échauffement : hors du
  chiffre, mais jamais escamotée.
- **Ressenti de séance : deux stockages, une valeur lue.** Forme 1-5 (`Feeling`)
  et difficulté 1-10 (`sessionRpe`, à ne pas confondre avec le `rpe` d'une série)
  vivent sur `ScheduledWorkout` (saisie Kadens : mobile à la clôture, ou web) et
  sur `ImportedActivity` (la montre, ramenée à l'échelle Kadens au mapping). La
  valeur affichée est celle de Kadens si elle existe, sinon celle des activités
  rattachées, **calculée à la lecture** (`ScheduledWorkoutRepository::ratingsFor`),
  jamais recopiée. Elle n'existe que sur une séance `DONE`. Saisir est
  **consigner** (`LOG`, propriétaire seul), le coach lit. L'API l'écrit si
  présente et ne l'efface jamais par un `null` : seul le web retire une note.
  Jamais dans `PlanFlattener`, l'ICS ni une page publique.
- **Progression = fork à la pose (règle ajustée).** Poser une séance dans un plan en
  crée une **copie privée** (`Workout.planLocal = true`), portée par le `PlanItem`.
  Éditer une séance placée (progression) ne touche ni la séance de bibliothèque ni
  les autres cases. Ces copies sont **exclues de la bibliothèque**
  (`WorkoutRepository::findLibraryForOwner`). Une séance datée issue d'un plan
  référence la **copie locale** (pas la séance biblio) : ses modifications se
  reflètent donc d'office au calendrier. Nuance qui remplace l'ancien « les items
  pointent la même séance partagée ».
  **Lignée (`Workout.origin`)** : chaque copie `planLocal` pointe la **racine**,
  la séance de bibliothèque d'origine (jamais une copie intermédiaire, SET NULL),
  posée par `WorkoutCloner` ; c'est elle qui dit que « Upper A » S10 est « Upper A »,
  même renommée. La fiche `/workout/{id}` liste les séances **faites** de la lignée
  (`findDoneInLineage`, poses directes au calendrier comprises). **La pose depuis la
  palette part du dernier réalisé** (`LineageSeed`) : structure de la dernière
  séance faite, réalisé logué reporté en prescrit (force uniquement, séries
  chiffrées, échauffement gardé), et la carte l'annonce. Duplication de semaine ou
  de plan et pose calendrier gardent le clone simple.
  **Les exercices faits hors programme ne sont pas reportés** (un ajout ponctuel de
  l'athlète ne devient pas une prescription sans le coach) : ils sont **signalés**
  là où l'on programme (« + 2 hors programme » sur la carte de palette, encart dans
  l'édition rapide d'une case et le compositeur, `OffProgramRecap`) et s'ajoutent
  d'un clic, valeurs reportées par `LineageSeed::prescribeFromLog()`. « Hors
  programme » = `LogComparator::offProgram()`, l'appariement même de l'analyse :
  une seule définition.
- **Plan vivant sur le calendrier.** L'instanciation est désormais **idempotente**
  (`PlanScheduler`, ex-`PlanInstantiator`) : la relancer resynchronise au lieu de
  dupliquer. `resync` est **add-only** — il ajoute au calendrier les cases posées
  après l'instanciation (`ScheduledWorkout.sourcePlanItem` + `planAnchorDate`) et ne
  touche jamais une séance datée existante (préserve dates/statuts, décision
  « préserver le réalisé »). Retirer une case supprime ses séances datées `PLANNED`
  et **préserve** les `DONE`/`MISSED`.
- **Coaching : le contenu appartient toujours à l'athlète.** Une relation
  `Coaching` (coach ↔ athlète, demande + acceptation, `CoachingStatus`) ne dit pas
  « qui possède » mais « qui a le droit d'aider ». Ce que le coach crée est posé
  avec `setOwner($athlete)` ; il n'est que **co-éditeur**, via une branche « coach
  accepté du propriétaire » ajoutée dans `WorkoutVoter`, `PlanTemplateVoter` et
  `ScheduledWorkoutVoter` (mémoïsée par `CoachingResolver`). Conséquences à ne pas
  casser : les repos owner-scoped, le repli `PlanScheduler::resync()` →
  `$template->getOwner()` et l'affichage chez l'athlète restent corrects sans
  condition ; l'athlète **garde son contenu** quand la relation se termine.
  **Ces droits sont écrits pour l'athlète (#66)** dans
  `components/_coaching_rights.html.twig` (bandeau d'accueil, cartes `/coaching`,
  formulaire de demande) : toute évolution de ces voters, d'`ExerciseVoter` ou
  d'une garde « propriétaire seul » (notes privées, `LOG`, partage, publication)
  doit y être répercutée, la liste ne doit rien promettre de faux. Les
  actions coach ne forkent aucun éditeur : elles créent la coquille et redirigent
  vers le compositeur / l'éditeur de plan normaux. `ROLE_COACH` s'accorde par
  commande (`app:user:promote-coach`), jamais depuis l'app. `GoalVoter` porte la
  même branche : la page athlète affiche ses échéances, elles doivent être
  ouvrables. Corollaire : toute vue accessible au coach doit se scoper sur
  **`$entity->getOwner()`**, jamais sur `$this->getUser()` (`GoalController::show`,
  les rattachements objectif↔plan et **`GoalController::prepare`** suivent cette
  règle — ancrer un plan sur une échéance vise le calendrier du propriétaire de
  l'objectif, avec en plus la garde « ce plan lui appartient » ; sur le lecteur, un
  coach posait les séances de son athlète chez lui).
  **L'éditeur de trame ne fait pas exception** : la garde de pose, l'owner des
  copies locales forkées, la duplication et l'owner passé à
  `PlanScheduler::rescheduleItem()` dérivent tous de `PlanTemplateController::ownerOf()`
  (= `$template->getOwner()`), et tout ce que le coach y crée reste à l'athlète.
  **Seule la palette s'élargit (#58)** : le coach y voit la bibliothèque de
  l'athlète **et la sienne** (`coachComposing()`), mais poser une de ses séances la
  copie d'abord chez l'athlète (`SharedWorkoutCopier::libraryCopyFor`, une seule
  copie par séance, retrouvée par `Workout.copiedFrom`), et la case part de cette
  copie. L'athlète ne voit donc jamais une séance qui n'est pas à lui, et sa lignée
  vit chez lui : les requêtes de lignée sont scopées sur le propriétaire de la
  racine, une case racinée chez le coach perdrait son « dernier réalisé ». Même logique pour
  `WorkoutController::duplicate` : la copie appartient au propriétaire de la
  source. Une copie qui atterrirait chez le coach serait inerte — ni posable au
  calendrier de l'athlète ni dans son plan, qui n'acceptent que son contenu.
  C'est le défaut, et l'écran le nomme (« Dupliquer chez <athlète> », #83) ;
  `target=mine` (« Copier chez moi ») passe par `SharedWorkoutCopier::copyFor`
  et donne au coach une séance pour lui, que l'athlète ne voit pas.
  **Portée des index (`CoachedLibrary`)** : les bibliothèques `/workout` et
  `/plan-template` listent **soi + ses athlètes en relation acceptée**, pour qu'un
  coach retrouve ce qu'il a composé (le contenu appartenant à l'athlète en
  sortait). La relation reste dirigée — les bibliothèques de mes coachs ne me
  regardent pas — et c'est une portée **de consultation seulement** : les
  sélecteurs de pose gardent `findLibraryForOwnerWithContent` (un seul
  propriétaire), celui de l'entité qu'on garnit — soi pour son calendrier,
  `$template->getOwner()` pour une trame. Aucun **droit** ne dérive de l'auteur :
  le coach voit/édite déjà tout le contenu de son athlète.
  **Origine coach (#80, règle révisée le 17/11/2026)** : `addedBy` (nullable, SET
  NULL) sur `Workout`, `PlanTemplate` et `ScheduledWorkout` dit **de qui vient** un
  contenu, jamais qui peut y toucher. Null = le propriétaire lui-même. Il est posé
  à un seul endroit, `ContentAuthorListener` (prePersist : utilisateur connecté ≠
  propriétaire), plus `PlanTransfer` (un don n'est pas une création ; il remet aussi
  `createdAt` au jour du don). Fait d'origine, jamais réécrit. Déduire des données
  existantes ne suffisait pas : séances et plans créés vides, poses au calendrier
  et dons ne laissaient aucune trace. Côté athlète : `components/_added_by`
  (pastille « Coach » des cartes et du calendrier, bandeau des pages), qui ne se
  rend que si l'auteur n'est pas le lecteur ; `ScheduledWorkout::getContributor()`
  crédite aussi le coach d'une séance datée posée par l'athlète depuis un plan du
  coach. Encart d'accueil sur sept jours glissants (`CoachContributions`, sans
  état « vu »). Corollaire en test : un `persist` fait après `loginUser()` passe
  par l'écouteur au nom de l'utilisateur connecté.
  À l'écran, une facette `owner` avec **« Moi » actif par défaut** et un badge de
  propriétaire sur les cartes des autres. Corollaire (#75) : les effectifs des
  puces se recalculent selon les puces actives des autres groupes, et une liste
  vide dit **pourquoi** (`components/_filter_empty.html.twig` : recherche, puces,
  ou « rien à toi » avec un lien vers chaque athlète qui a du contenu) — sans
  quoi un coach croit que ce qu'il vient de créer pour son athlète a disparu.
- **Amis (#126) : une amitié n'ouvre que le flux, en lecture.** `Friendship`
  ne donne aucun droit (aucun voter ne la lit) : elle fait entrer les séances de
  salle faites de l'autre dans son flux, rien d'autre. Ce que le flux montre est
  écrit une fois (`ScheduledWorkoutRepository::feedQuery()`), et la copie d'une
  séance d'ami passe par `LineageSeed` et `SharedWorkoutCopier`. Invariants :
  [`docs/feature-friends.md`](./docs/feature-friends.md).
- **Badges (#145) : la règle en code, le badge en base, le serveur décide.** Les
  dépôts sont publics : le code n'a que des types de règles (`BadgeRule`), un
  badge est une ligne (`app:badges:import`, secrets sous `var/badges/`, jamais
  dans le dépôt ni dans le HTML avant déblocage). Tout est recalculé depuis le
  réalisé à chaque écriture suivie (`BadgeTriggerListener`), ce qui révoque ce
  dont la preuve a disparu. Pas de rétroactivité (`APP_BADGES_LAUNCH`).
  Invariants : [`docs/feature-badges.md`](./docs/feature-badges.md).
- **Copier une séance chez un autre (#58) ne référence jamais un exercice qu'il
  ne peut pas lire.** Coach → athlète (`/coach/athlete/{id}/workout/copy`) et
  copie depuis le lien public (`/workout/shared/{token}/copy`) passent par
  `SharedWorkoutCopier` : un exercice perso de l'auteur que `ExerciseVoter::VIEW`
  refuse au destinataire est recopié dans sa bibliothèque (homonyme de même
  activité réutilisé, jamais de `refKey`). Ce n'est pas du confort : la FK
  `prescribed_exercise.exercise_id` est en RESTRICT, une référence croisée
  empêcherait l'auteur de supprimer son exercice. Entre coach et athlète en
  relation acceptée, le voter dit oui : la référence reste, comme au compositeur.
  **Les plans suivent la même règle** (`SharedPlanCopier` : copie publique,
  « Un de mes plans » sur la fiche coach) et une de plus : chaque case se
  **re-racine** dans la bibliothèque du destinataire (une copie par racine). Un
  plan peut aussi être **donné** depuis son éditeur (« Transférer ce plan à »,
  `PlanTransfer`) : il change de propriétaire, le coach reste co-éditeur. Gardes :
  propriétaire seul, athlète accepté, plan **jamais posé au calendrier** (ses
  séances datées pointeraient des cases parties chez l'athlète). Ni le bloc-notes
  privé ni les objectifs ne passent, ni à la copie ni au transfert.
- **Le bloc-notes privé est la seule exception à « le coach voit tout ».**
  `Workout.notes` et `PlanTemplate.notes` (TEXT nullable) sont un fourre-tout du
  **propriétaire seul** : brouillon, déroulé en vrac. À distinguer de
  `description`, qui s'adresse à un lecteur (coach, partage public, export). La
  portée est doublée : le composant `components/_private_notes.html.twig` ne se
  rend que pour l'owner (comparaison **par `id`** — `owner` peut être un proxy que
  Twig comparerait attribut par attribut), et `updateMeta` refuse `field=notes` en
  403 hors propriétaire — l'attribut `EDIT` de la route ne suffit pas, c'est
  justement celui que le coach possède, et l'endpoint renvoie la valeur persistée
  (donc écrire, ce serait lire). À ne pas casser : le champ n'entre **jamais** dans
  `PlanFlattener` — c'est ce qui garantit qu'aucune vue de consultation, page
  publique, export Excel ou flux ICS ne le laisse fuiter. `WorkoutCloner` ne le
  copie pas non plus (le fork à la pose le dupliquerait dans chaque case d'un plan).
  **Le pendant côté coach (#65) vit sur la relation, jamais sur le contenu** :
  `Coaching.coachNotes`, une note par athlète, écrite depuis la fiche
  (`/coach/athlete/{id}/notes`) et rappelée dans les éditeurs via
  `CoachingRepository::findAcceptedRelation()` (null pour l'athlète et pour soi).
  Tout le reste d'une séance ou d'un plan est lu par l'athlète, et l'écran le dit
  (`components/_visible_to`). Effacée à la fin de la relation (la ligne survit et
  peut se rouvrir).
- **Objectif ↔ Plan : relation N:N, libre et réversible.** Table de jointure
  `plan_template_goal`, côté propriétaire sur `PlanTemplate` (`addGoal`/`removeGoal`,
  qui maintiennent **les deux côtés** — sinon un fragment re-rendu par Turbo Stream
  dans la même requête montre un état périmé). Plusieurs plans par objectif (prépa
  en blocs : base puis spécifique) et plusieurs objectifs par plan. Le lien
  **documente l'intention**, il ne contraint ni les dates ni le contenu : l'ancrage
  réel au calendrier reste `app_goal_prepare` (qui rattache au passage, pour que le
  lien ne se perde plus). Se pose et se défait des deux côtés : bandeau `#plan-goals`
  dans l'éditeur de plan, section « Plans de préparation » sur la fiche objectif.
  Jamais affiché sur la page publique d'un plan (les objectifs sont privés).
- **Séances et plans : privés par défaut, partage par lien opt-in (#61).** Aucune
  page publique tant que le **propriétaire** (jamais son coach, 403) n'a pas ouvert
  le partage : `shareToken` nullable, jeton aléatoire de 128 bits posé par
  `ShareLink`, seul porteur des adresses `/s/{token}` et `/s/plan/{token}` (le slug
  ne nomme plus que le fichier d'export). Arrêter = effacer le jeton : l'ancien
  lien rend la même 404 qu'un jeton inventé, repartager en tire un nouveau. Une
  case de plan (`planLocal`) n'a jamais de jeton, elle se lit sous celui de son
  plan (`/s/plan/{token}/seance/{item}`). Donner un plan (`PlanTransfer`) le rend
  privé. Copie depuis le lien et plage de semaines suivent le même jeton.
- **Récit d'objectif : privé par défaut, publication opt-in (#42).** Un objectif
  porte un récit en blocs (`GoalBlock` : texte, photo, activité importée, séance
  faite). Les blocs de référence ne recopient aucun chiffre (`GoalStory`). Seul le
  **propriétaire** publie (`/s/goal/{slug}`, le coach co-écrit mais prend un 403) ;
  la page publique ne montre jamais les plans. Premier stockage de fichiers de
  l'app : photos sous `var/uploads/` (hors `public/`, hors rsync, **à sauvegarder**),
  servies par contrôleur, réduites et purgées de leur EXIF côté navigateur, sans
  GD côté serveur. Invariants : [`docs/feature-goal-story.md`](./docs/feature-goal-story.md).
- **Création sans écran intermédiaire.** « Nouvelle séance » / « Nouveau plan » sont
  des **POST** qui créent un brouillon titré par défaut (plan : 4 semaines) et
  redirigent vers l'éditeur avec `rename=1`, qui ouvre le titre en édition en ligne.
  Il n'y a plus de `WorkoutType` ni de `PlanTemplateType`. Le slug **suit le titre**
  à chaque renommage (aucun lien public n'en dépend depuis #61) ;
  `SlugGenerator::derivesFrom` évite seulement de le régénérer à titre inchangé.
  **Corollaire (#115) : le brouillon abandonné.** Titre par défaut et aucune
  trace d'intention (contenu, description, note, partage, pose, objectif) :
  `abandonedDraftCondition()` de `WorkoutRepository` / `PlanTemplateRepository`
  en est la seule écriture, à compléter si un nouveau champ de contenu apparaît.
  Les listes et la palette le **masquent** tout de suite ; `DraftPurger` ne le
  **supprime** qu'après 24 h (un onglet ou un préchargement Turbo peut encore le
  tenir), via `/cron/drafts` (tâche quotidienne du Manager Infomaniak, même
  secret que `/cron/intervals`) ou `app:drafts:purge`.
- **Métadonnées : édition en ligne uniquement.** Titre, description et nombre de
  semaines n'ont plus de formulaire de repli — c'est un choix assumé : sans JS, ces
  trois champs ne sont pas modifiables (le reste des éditeurs garde son repli par
  redirection). Les routes `edit` de séance et de plan sont donc en **GET seul**.
- **Pas d'inscription publique.** Les comptes se créent en console
  (`app:user:create`, rôle ROLE_USER), comme les promotions (`app:user:promote`,
  `app:user:promote-coach`, `app:user:promote-super-admin`). Les rôles sont
  **plats** (aucun `role_hierarchy`) : `ROLE_SUPER_ADMIN` n'ouvre que le
  back-office `/admin` (messages programmés,
  [`docs/feature-custom-messages.md`](./docs/feature-custom-messages.md)). L'app n'expose que ce que le titulaire du compte peut
  changer lui-même : son mot de passe et son pseudo, dans `/profile/settings`.
  Pas de réinitialisation par email : « Mot de passe oublié ? » sur `/login`
  renvoie vers l'administrateur, qui en redéfinit un par `app:user:reset-password`.
  L'email reste un identifiant fixe côté console.
- **Le pseudo s'affiche, l'email identifie.** `User.username` est facultatif,
  unique (collation `utf8mb4_general_ci` : insensible à la casse et aux accents),
  sans `@`, modifiable à volonté. Connexion, coaching, API et console restent sur
  l'email. **Un seul endroit décide du nom affiché** : `User::getDisplayName()`
  (pseudo, sinon email), `displayName` en Twig ; écrire `userIdentifier` pour
  nommer quelqu'un ignore son pseudo. Tant qu'il n'y en a pas, `base.html.twig`
  pose une invitation (`components/_username_prompt`) ; « Non merci » est
  mémorisé en base (`usernamePromptDismissedAt`), la croix ne vaut que pour la
  session du navigateur.
- **Dans le compositeur, l'historique suit le PROPRIÉTAIRE de la séance ; sur la
  fiche d'un exercice, il suit SOI.** Ce n'est pas une incohérence, ce sont deux
  questions. `/exercise/{id}` répond à « est-ce que **je** progresse » sur un
  exercice de la bibliothèque globale, que tout le monde pratique : il reste scopé
  sur `$this->getUser()`. `/workout/{id}/edit` compose une séance, qui a un
  propriétaire : le compteur d'exécutions de la palette, les records du panneau
  déplié (`historyFor()`) et le volume du bandeau se lisent sur
  `$workout->getOwner()`, comme `libraryContext()`. Un coach qui règle une charge
  lit les chiffres de son athlète ; les siens ne disent rien de ce qu'il prescrit.
  **Corollaire : un lien ne change jamais de sujet en silence.** Les deux portées
  coexistent tant qu'aucun chemin ne fait passer de l'une à l'autre sans le dire —
  ce que faisait « Voir la trajectoire », qui envoyait le coach de l'athlète à
  lui-même. Le coach a donc son propre espace de lecture, gardé par
  `CoachController::denyUnlessCoachOf()` : `/coach/athlete/{id}/exercise/{exId}`,
  `/stats`, `/history`, `/calendar/{date}` (#77), qui rendent les **mêmes**
  templates au nom de quelqu'un d'autre (paramètre `subject`, null = soi ; les
  services `ExerciseTrajectory`, `TrainingStats`, `TrainingHistory` et
  `CalendarWeek` prennent n'importe quel `User`). L'agenda coach garde les gestes
  `EDIT` (statut, déplacer, retirer) et perd ce qui parle du calendrier du
  lecteur (ajout depuis sa bibliothèque, export, ICS) ; après un geste sur la
  séance d'un autre, `ScheduledWorkoutController::redirectToCalendarOf()` ramène
  dans l'agenda du **propriétaire**, jamais dans celui du lecteur. Règle
  à tenir de ce côté : un template servi aux deux calcule ses destinations depuis
  `subject` — un lien interne oublié (fenêtre `?range=`, retour) ramènerait le
  coach sur ses propres données au clic suivant.
  Le seul élément du compositeur qui reste au lecteur est la **silhouette**
  (`User.bodySilhouette`) — c'est un réglage d'affichage, pas une donnée. Il ne se
  dérive jamais de `User.sex`, qui est nullable, accepte « autre » et sert au DOTS.
- **Le retour dit d'où l'on vient, pas où aller (`?from=`).** Une séance s'ouvre
  depuis six endroits et n'avait qu'un retour écrit en dur vers son index — faux
  cinq fois sur six, et carrément en impasse depuis l'éditeur de plan (la copie
  locale `planLocal` est exclue de la bibliothèque). L'ancre de contexte est un
  jeton porté par la query, en trois temps : `back_to(kind, id)` le pose sur un
  lien sortant, `back_carry()` le reconduit au saut suivant (sans quoi la chaîne
  casse au premier), `components/_backlink.html.twig` l'affiche. Elle vise le
  **conteneur d'origine** (le plan, la vue calendrier), pas l'écran précédent :
  depuis le compositeur ouvert via un plan, on repart au plan, sans remonter
  maillon par maillon. Invariants : le jeton ne porte **jamais d'URL**, seulement
  un type et une clé résolus contre une table fermée de routes
  (`App\Http\BackTarget`, garde-fou testé) — aucune redirection ouverte n'est
  possible ; les droits se vérifient **avant** le libellé, un titre de plan étant
  privé — de même pour `athlete-<id>` / `athlete-log-<id>` /
  `athlete-cal-<id>-<Y-m-d>`, gardés par la relation
  acceptée : l'adresse d'un athlète ne se laisse pas deviner dans la query ; et
  un jeton illisible, périmé ou hors droits **n'est pas une erreur**, il se lit
  comme une absence et la page retombe sur son retour d'origine.
  Corollaire côté PWA : `from` est retiré de la clé de cache du service worker
  (`cacheKey()` dans `public/sw.js`), sinon le hors-ligne se fragmenterait par
  contexte d'entrée — les autres paramètres (`range`, `run`) restent dans la clé,
  eux changent le contenu rendu.
- **Aucune IA dans l'app.** Le remplissage de la biblio passe par une commande
  d'import JSON (Phase 3), pas d'API en prod.
- **Un exercice a une identité (`refKey`) et des libellés (`name`, `nameEn`),
  et ce sont deux choses.** `app:import-exercises` apparie sur la clé, pas sur le
  nom : renommer une entrée de `data/exercises.json` la **met à jour** au lieu
  d'en créer une seconde — ce qui détacherait tout l'historique, qui indexe sur
  `Exercise.id`. La clé est réservée à la globale (unique en base, donc jamais
  posée en `--owner`) et **ne change plus une fois posée**. Le nom anglais n'est
  pas de l'i18n Symfony mais une donnée métier : l'UI reste française en dur,
  seuls les noms d'exercices suivent `User.exerciseLanguage`, et l'anglais
  retombe sur le français quand `nameEn` est vide. **Un seul endroit décide du
  libellé** — `ExerciseNaming`, via `exercise_name()` en Twig ; écrire
  `exercise.name` dans un template court-circuite la préférence. Cadrage complet,
  règles d'adoption (`formerNames`), parité `TextNormalizer` ↔ `assets/search.js`
  et marche à suivre en prod :
  [`docs/feature-exercise-naming.md`](./docs/feature-exercise-naming.md).

---

## 4. Conventions de rangement (ne jamais improviser l'emplacement)

- Enum PHP → `src/Enum/` (backed enum `enum X: string`)
- Service métier → `src/Service/` (autowiring)
- Brique HTTP transverse (forme d'une réponse d'erreur ou de succès, garde-fou de
  format, **charge utile entrante d'une API**) → `src/Http/`, comme
  `src/Doctrine/` pour les briques ORM : ce n'est ni du métier ni un contrôleur
- Écouteur d'événement (kernel ou Doctrine) → `src/EventListener/`
- Repository → `src/Repository/` (un par entité)
- Form type → `src/Form/`
- Commande console → `src/Command/`
- Contrôleur Stimulus → `assets/controllers/`, suffixe `_controller.js`
- Fragment Twig réutilisable → `templates/components/`

Arborescence cible complète : `ROADMAP.md §3`.

---

## 5. Design system

Identité **« Presse »** : papier froid, encre quasi noire, **un seul accent
rouge**, rayon 0, aucune ombre, titres en condensé capitales. Issue de la
maquette Claude Design « Séance — Refonte », qui a servi de test avant
généralisation. Remplace l'ancienne identité « Carnet clair ».

- **Source de vérité des tokens** : [`assets/styles/tokens.css`](./assets/styles/tokens.css)
  (primitives `--kd-*` + tokens sémantiques `--color-*`, `--font-*`).
- **Guide d'usage, responsive, accessibilité, patterns** :
  [`docs/design-system.md`](./docs/design-system.md).
- **Socle transverse** (a11y, focus, tactile, impression) :
  [`assets/styles/base.css`](./assets/styles/base.css), importé avant
  `components.css` — ses règles sont des défauts surchargeables.

Règles non négociables :
1. **Jamais de couleur ou de police en dur** dans un template/composant. Toujours
   un token sémantique.
2. **La couleur porte du sens.** Le rouge est réservé aux actions primaires, à
   l'intensité et à l'échec. Les **activités** ont leur palette « Vif »
   (`--color-activity-*`) : la dominante d'une séance en aplat, la deuxième en
   bande, l'icône toujours là. Elle est **personnalisable par le lecteur**
   (`User.activityColors`, écarts au défaut seulement, injectés en
   `<style>:root` par `ActivityPalette`), avec un plancher AA sous texte blanc.
   Un composant ne la lit **que** via les classes porteuses `kd-act--*` /
   `kd-act2--*` (macro `activity.surface()`), jamais `--color-activity-*` en
   direct. Toute autre **catégorie** (région musculaire, rôle de bloc) se code
   par son rang dans l'échelle de gris `--color-cat-1..4`, jamais par une teinte
   inventée. Les statuts gardent leurs tokens dédiés ; les types de série
   détaillée se réduisent à deux axes (encre/rouge, plein/contour). **Une
   exception, bornée à `/profile/history`** : les cinq groupes musculaires
   (`--color-muscle-*`), qui ne tiennent pas dans quatre gris sur une pastille de
   6 px — cadrage et portée dans `docs/design-system.md` §2, à ne pas étendre.
3. Nouvelle valeur → primitive `--kd-*` d'abord, puis token sémantique.
4. **Le condensé capitales ne touche pas au contenu saisi.** Titre de page,
   bouton, onglet, rôle de bloc : Barlow Condensed uppercase. Nom d'exercice, de
   séance, d'athlète, intitulé d'objectif : Barlow, casse normale.
5. Polices (Barlow Condensed / Barlow / IBM Plex Mono) **self-hostées**,
   régénérées par [`tools/fetch-fonts.sh`](./tools/fetch-fonts.sh) —
   `assets/styles/fonts.css` est généré, ne jamais l'éditer à la main.
6. **Un token de couleur se déclare deux fois.** `tokens.css` porte un second
   jeu, sous `[data-theme="dark"]`, que le **site n'active jamais** : il existe
   pour le mobile, qui a un réglage de thème et un écran qu'on regarde une heure
   en salle. `app:tokens:export` refuse de publier un `--color-*` qui ne serait
   déclaré que d'un côté — sans quoi un token ajouté partirait avec sa valeur
   papier sur un écran nuit, sans rien signaler. Règle de dérivation, table des
   tokens immobiles et plancher AA : `docs/design-system.md` §10.
7. **Trois points de rupture, et rien d'autre : 560 / 900 / 1200.** Ils ne
   peuvent pas être tokenisés (`@media` n'accepte pas `var()`, et il n'y a pas
   de build CSS) : c'est une convention documentée à tenir à la main.

---

## 6. Tests

Un test vérifie un **comportement**, jamais une présentation. Revue de la
suite (#130) : les tests de libellé et de balisage cassaient à chaque retouche
d'interface sans jamais attraper de vrai bug.

- **Unitaire** pour la logique métier (`src/Service/`, enums, voters) : calculs,
  règles, invariants. C'est le socle, et il ne coûte presque rien à l'exécution.
- **Fonctionnel** (`WebTestCase`) pour ce qu'un test unitaire ne voit pas :
  droits et cloisonnement (403/404, ce qu'un lecteur voit ou non des données
  d'un autre), effets en base d'une action, cible d'un Turbo Stream, contrat de
  l'API mobile (champs, absence des notes privées). Un sélecteur sert à
  **trouver** la donnée à vérifier, pas à vérifier le balisage.
- **Pas de test** pour un libellé, un accord, une classe CSS, un ordre de
  sections, une icône ou le câblage `data-action` d'un contrôleur Stimulus. Un
  ticket purement visuel se vérifie à la main dans le navigateur, et ne reçoit
  pas de test.

Question à se poser avant d'écrire un test : une régression qu'il attraperait
casserait-elle quelque chose pour l'utilisateur, ou seulement la maquette ?

---

## 7. État d'avancement

Toutes les phases du `ROADMAP.md` sont livrées : socle Symfony (Docker,
MariaDB, CI/CD), design tokens posés, identité **« Presse »** déployée sur
toutes les vues, relation coach ↔ athlète, paramètres de compte.

**Chantier ouvert — Kadens Live (suivi de séance en direct).** État des
tickets, cadrage complet et invariants à ne pas casser :
[`docs/feature-live-tracking.md`](./docs/feature-live-tracking.md).
Historique narratif lot par lot, y compris ce chantier :

---

**Ne pas mettre à jour CLAUDE.md pour un ticket livré.** Un ticket qui avance
ou se termine se documente à deux endroits seulement :
- [`docs/feature-live-tracking.md`](./docs/feature-live-tracking.md) : coche la
  case du ticket, ajoute/actualise ses invariants (« ce qui a été tranché en le
  faisant ») ;

CLAUDE.md doit rester consultable en entier à chaque session sans faire
exploser le contexte : s'il redevient long, c'est le signe qu'un détail de
feature s'y est réinstallé — à déplacer, pas à laisser grossir.
