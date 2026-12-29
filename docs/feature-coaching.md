# Coaching

Règle résumée dans `CLAUDE.md` §3. Ce document porte le détail et les invariants
à ne pas casser.

**Coaching : le contenu appartient toujours à l'athlète.** Une relation
`Coaching` (coach ↔ athlète, demande + acceptation, `CoachingStatus`) ne dit pas
« qui possède » mais « qui a le droit d'aider ». Ce que le coach crée est posé
avec `setOwner($athlete)` ; il n'est que **co-éditeur**, via une branche « coach
accepté du propriétaire » ajoutée dans `WorkoutVoter`, `PlanTemplateVoter` et
`ScheduledWorkoutVoter` (mémoïsée par `CoachingResolver`).

Conséquences à ne pas casser : les repos owner-scoped, le repli
`PlanScheduler::resync()` → `$template->getOwner()` et l'affichage chez
l'athlète restent corrects sans condition ; l'athlète **garde son contenu**
quand la relation se termine.

## Les droits affichés à l'athlète

**Ces droits sont écrits pour l'athlète (#66)** dans
`components/_coaching_rights.html.twig` (bandeau d'accueil, cartes `/coaching`,
formulaire de demande) : toute évolution de ces voters, d'`ExerciseVoter` ou
d'une garde « propriétaire seul » (notes privées, `LOG`, partage, publication)
doit y être répercutée, la liste ne doit rien promettre de faux.

## Portée : toujours le propriétaire

Les actions coach ne forkent aucun éditeur : elles créent la coquille et
redirigent vers le compositeur / l'éditeur de plan normaux. `ROLE_COACH`
s'accorde par commande (`app:user:promote-coach`), jamais depuis l'app.
`GoalVoter` porte la même branche : la page athlète affiche ses échéances, elles
doivent être ouvrables. Corollaire : toute vue accessible au coach doit se
scoper sur **`$entity->getOwner()`**, jamais sur `$this->getUser()`
(`GoalController::show`, les rattachements objectif↔plan et
**`GoalController::prepare`** suivent cette règle — ancrer un plan sur une
échéance vise le calendrier du propriétaire de l'objectif, avec en plus la garde
« ce plan lui appartient » ; sur le lecteur, un coach posait les séances de son
athlète chez lui).

**L'éditeur de trame ne fait pas exception** : la garde de pose, l'owner des
copies locales forkées, la duplication et l'owner passé à
`PlanScheduler::rescheduleItem()` dérivent tous de
`PlanTemplateController::ownerOf()` (= `$template->getOwner()`), et tout ce que
le coach y crée reste à l'athlète.

## Palette et duplication

**Seule la palette s'élargit (#58)** : le coach y voit la bibliothèque de
l'athlète **et la sienne** (`coachComposing()`), mais poser une de ses séances
la copie d'abord chez l'athlète (`SharedWorkoutCopier::libraryCopyFor`, une
seule copie par séance, retrouvée par `Workout.copiedFrom`), et la case part de
cette copie. L'athlète ne voit donc jamais une séance qui n'est pas à lui, et sa
lignée vit chez lui : les requêtes de lignée sont scopées sur le propriétaire de
la racine, une case racinée chez le coach perdrait son « dernier réalisé ».

Même logique pour `WorkoutController::duplicate` : la copie appartient au
propriétaire de la source. Une copie qui atterrirait chez le coach serait inerte
— ni posable au calendrier de l'athlète ni dans son plan, qui n'acceptent que
son contenu. C'est le défaut, et l'écran le nomme (« Dupliquer chez \<athlète> »,
#83) ; `target=mine` (« Copier chez moi ») passe par
`SharedWorkoutCopier::copyFor` et donne au coach une séance pour lui, que
l'athlète ne voit pas.

## Portée des index

**Portée des index (`CoachedLibrary`)** : les bibliothèques `/workout` et
`/plan-template` listent **soi + ses athlètes en relation acceptée**, pour qu'un
coach retrouve ce qu'il a composé (le contenu appartenant à l'athlète en
sortait). La relation reste dirigée — les bibliothèques de mes coachs ne me
regardent pas — et c'est une portée **de consultation seulement** : les
sélecteurs de pose gardent `findLibraryForOwnerWithContent` (un seul
propriétaire), celui de l'entité qu'on garnit — soi pour son calendrier,
`$template->getOwner()` pour une trame. Aucun **droit** ne dérive de l'auteur :
le coach voit/édite déjà tout le contenu de son athlète.

## Origine d'un contenu (`addedBy`)

**Origine coach (#80)** : `addedBy` (nullable, SET NULL) sur `Workout`,
`PlanTemplate` et `ScheduledWorkout` dit **de qui vient** un contenu, jamais qui
peut y toucher. Null = le propriétaire lui-même. Il est posé à un seul endroit,
`ContentAuthorListener` (prePersist : utilisateur connecté ≠ propriétaire), plus
`PlanTransfer` (un don n'est pas une création ; il remet aussi `createdAt` au
jour du don). Fait d'origine, jamais réécrit. Déduire des données existantes ne
suffisait pas : séances et plans créés vides, poses au calendrier et dons ne
laissaient aucune trace. Côté athlète : `components/_added_by` (pastille
« Coach » des cartes et du calendrier, bandeau des pages), qui ne se rend que si
l'auteur n'est pas le lecteur ; `ScheduledWorkout::getContributor()` crédite
aussi le coach d'une séance datée posée par l'athlète depuis un plan du coach.
Encart d'accueil sur sept jours glissants (`CoachContributions`, sans état
« vu »). Corollaire en test : un `persist` fait après `loginUser()` passe par
l'écouteur au nom de l'utilisateur connecté.

## Facette de propriétaire

À l'écran, une facette `owner` avec **« Moi » actif par défaut** et un badge de
propriétaire sur les cartes des autres. Corollaire (#75) : les effectifs des
puces se recalculent selon les puces actives des autres groupes, et une liste
vide dit **pourquoi** (`components/_filter_empty.html.twig` : recherche, puces,
ou « rien à toi » avec un lien vers chaque athlète qui a du contenu) — sans quoi
un coach croit que ce qu'il vient de créer pour son athlète a disparu.

## La fiche athlète (`/coach/athlete/{id}`)

On l'ouvre pour **lire** ce que l'athlète vient de faire, et on programme
ensuite, le plus souvent dans son plan. Elle a donc la forme du profil : un
en-tête (`AthleteHeadline`, quelques agrégats), puis quatre onglets
(`AthleteTab`, liens `?tab=`), dont chacun ne charge que ce qu'il montre.

- **Suivi** (par défaut). Trois cartes, les trois dernières séances **faites**
  quelle que soit leur date (`SessionRecaps`) ; le reste des quatre dernières
  semaines en lignes, manquées et pas cochées comprises (`RecentSessions`) ; sa
  semaine ; les prochaines séances et échéances. Une séance n'est jamais montrée
  à la fois en carte et en ligne.
- **Programmation**. Ses plans et ses séances, avec « Placer » et « Poser » sur la
  ligne. `?plan=` (page d'un plan, « Placer dans son agenda ») y ouvre la bonne.
- **Fiche** et **Stats** : les fragments du profil, en `own: false`.

Une carte ne calcule rien : volume par `LogMetrics`, écart au prévu par
`LogComparator`, sortie de la montre par `ImportedActivityPresenter`, phrase d'un
exercice par `LoggedExerciseSummary` (partagée avec le flux d'amis). Une séance
cochée sans détail le dit, elle ne se remplit pas avec le prescrit.

**La semaine est la grille du calendrier** (`calendar/_week_grid`), avec ses
gestes. Son jeton de retour est `athlete-week-<id>-<date>`, distinct
d'`athlete-cal` (l'agenda entier) : déplacer une séance hors de la semaine ramène
sur la fiche, à la semaine d'arrivée. Un statut changé d'ici demande en plus la
relecture de la page, parce que les cartes et l'en-tête en dépendent.
Changer de semaine ne remplace que le `<turbo-frame>` `semaine-athlete` : la page
ne défile pas, l'adresse suit sans empiler l'historique (`replace`).
« Modifier cette semaine » ouvre l'éditeur du plan en cours à l'ancre
`#semaine-N` ; le numéro vient de l'ancre du plan (`AthleteHeadline::weekOf()`).
Les liens de Programmation portent `athlete-program-<id>`, pour y revenir.

## Historique : de qui parle-t-on

**Dans le compositeur, l'historique suit le PROPRIÉTAIRE de la séance ; sur la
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
`EDIT` (statut, déplacer, retirer) et perd ce qui parle du calendrier du lecteur
(ajout depuis sa bibliothèque, export, ICS) ; après un geste sur la séance d'un
autre, `ScheduledWorkoutController::redirectToCalendarOf()` ramène dans l'agenda
du **propriétaire**, jamais dans celui du lecteur.

Règle à tenir de ce côté : un template servi aux deux calcule ses destinations
depuis `subject` — un lien interne oublié (fenêtre `?range=`, retour) ramènerait
le coach sur ses propres données au clic suivant.

Le seul élément du compositeur qui reste au lecteur est la **silhouette**
(`User.bodySilhouette`) — c'est un réglage d'affichage, pas une donnée. Il ne se
dérive jamais de `User.sex`, qui est nullable, accepte « autre » et sert au
DOTS.
