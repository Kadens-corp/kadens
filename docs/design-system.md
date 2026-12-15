# Design system — Kadens

Référence visuelle de l'application. Elle décrit l'identité, les tokens et les
patterns de composants. La source de vérité des valeurs est
[`assets/styles/tokens.css`](../assets/styles/tokens.css) : ce document explique
comment et quand les utiliser, il ne les redéfinit pas.

Origine : maquette Claude Design « Séance — Refonte », qui a servi de test à la
nouvelle direction avant sa généralisation. Elle remplace l'identité « Carnet
clair » (papier crème, terracotta, olive, Space Grotesk / Instrument Sans /
JetBrains Mono) sur **toutes** les vues.

---

## 1. Identité — « Presse »

Registre éditorial sportif. Papier froid, encre quasi noire, **un seul accent**
rouge. Aucune forme arrondie, aucune ombre : tout se joue au filet `1px` et aux
aplats. Titres en condensé capitales, valeurs et métadonnées en mono. La densité
vient du contraste typographique, pas de la couleur.

Deux principes tiennent tout le reste :

1. **La couleur porte du sens.** Le rouge marque les actions primaires,
   l'intensité et l'échec. Les **activités** ont leur propre palette, que chaque
   lecteur peut changer (§2, « Code activité ») : c'est ce qu'on cherche d'un
   regard dans un calendrier. Le reste vit en niveaux de gris : une région
   musculaire ou un rôle de bloc se code par sa **place dans l'échelle
   catégorielle**, pas par une teinte propre.
2. **Le contraste avant la pâleur.** Un texte estompé l'est parce que l'encre
   pleine est à 19:1, pas parce qu'il est pâle. Tout token `--color-text-*` tient
   au moins 4.5:1 sur `--color-surface-raised`.

---

## 2. Couleurs

### Neutres papier
La hiérarchie de profondeur va à l'envers de l'habitude : plus une surface est
« haute », plus elle est claire, posée sur un fond de page plus foncé.

| Token | Valeur | Usage |
|---|---|---|
| `--color-bg` | `#dcdcd7` | fond de page |
| `--color-surface` | `#f7f7f5` | fond de carte / conteneur |
| `--color-surface-raised` | `#ffffff` | en-têtes, cartes internes, cellules |
| `--color-surface-subtle` | `#fbfbf9` | encarts, ligne de série de travail |
| `--color-surface-hover` | `#fafaf8` | survol de ligne |
| `--color-fill` | `#f3f3f1` | tags / badges neutres |
| `--color-track` | `#ecece8` | pistes de barres, séparateurs |
| `--color-scrim` | encre à 42 % | voile sous un calque : modale, feuille mobile |

### Aplat encre
Le hero de séance, les en-têtes de tableau et l'onglet actif s'inversent. Une
famille dédiée évite d'écrire des `rgba()` blancs à la main.

| Token | Valeur | Usage |
|---|---|---|
| `--color-surface-ink` | `#0b0b0b` | fond des aplats inversés |
| `--color-on-ink` | `#ffffff` | texte sur aplat encre |
| `--color-on-ink-muted` | `rgba(255,255,255,.60)` | texte secondaire sur encre |
| `--color-on-ink-faint` | `rgba(255,255,255,.45)` | labels mono sur encre |
| `--color-border-on-ink` | `rgba(255,255,255,.18)` | filets sur encre |
| `--color-primary-on-ink` | `#f0544c` | accent lisible sur encre |

### Encre (texte)
Tous ces tokens sont garantis **≥ 4.5:1 sur `--color-surface-raised`**.

| Token | Valeur | Contraste | Usage |
|---|---|---|---|
| `--color-text` | `#0b0b0b` | 19:1 | texte principal |
| `--color-text-strong` | `#1a1a1a` | 16:1 | intitulés forts sur carte |
| `--color-text-secondary` | `#5c5c56` | 7.4:1 | texte secondaire |
| `--color-text-soft` | `#6e6e68` | 5.6:1 | descriptions |
| `--color-text-faint` | `#75756e` | 5.2:1 | labels mono, texte estompé |
| `--color-text-placeholder` | `#7a7a73` | 4.8:1 | placeholders |

### Accent — rouge
| Token | Valeur | Usage |
|---|---|---|
| `--color-primary` | `#d8261e` | boutons primaires, liens, intensité (5.0:1) |
| `--color-primary-hover` | `#a81a14` | survol d'un **texte** rouge (7.4:1) |
| `--color-primary-bright` | `#f03127` | survol d'un **aplat** rouge plein |
| `--color-primary-tint` | `#fbe9e8` | fond teinté |
| `--color-primary-track` | `#e8c9c7` | piste de jauge d'intensité |
| `--color-on-primary` | `#ffffff` | texte sur aplat rouge |

> Deux survols distincts, ce n'est pas une redondance : un aplat rouge doit
> **s'éclaircir** au survol (le foncer le referme), un texte rouge doit
> **foncer**. Confondre les deux donne un bouton primaire qui s'éteint.

**Rampe d'intensité 1-10** (`.kd-step[data-step]`, qui pose `--heat` et
`--step`) : de `--color-primary-track` à `--color-primary` sur les sept premiers
crans, puis jusqu'à `--color-primary-on-tint`. Trois tokens mélangés par
`color-mix()`, aucune teinte de plus. Elle peint l'escalier de difficulté et la
jauge du RPE ; c'est la même que l'app mobile (`EffortSelector`), dérivée des
mêmes tokens.

### Échelle catégorielle
Pour les catégories qui se **comparent en volume** : régions anatomiques, rôles
de bloc. Elle sert aux **séries d'un graphique** et aux aplats de catégorie,
jamais à du texte : ordonnée du plus dense au plus clair, elle se lit comme une
hiérarchie de volume. Les activités n'y sont plus (cf. ci-dessous).

| Token | Valeur | Classe utilitaire |
|---|---|---|
| `--color-cat-1` | `#0b0b0b` | `.kd-cat--1` |
| `--color-cat-2` | `#4a4a46` | `.kd-cat--2` |
| `--color-cat-3` | `#8a8a82` | `.kd-cat--3` |
| `--color-cat-4` | `#c9c9c2` | `.kd-cat--4` |

Une échelle **ordinale à cinq crans** (la forme ressentie, très faible → très en
forme) ne réclame pas un cinquième gris : le cran le plus bas est un simple
**contour** (`.kd-cat--outline`, fond papier, filet `--color-border-strong`).
C'est l'axe plein/contour déjà utilisé par les types de série, pas une teinte de
plus.

### Code activité — palette « Vif », personnalisable
Issue de la maquette Claude Design « Couleurs activités » (issue #35, piste
**1b**). Une activité se lit deux fois : par son **icône**, toujours présente,
et par sa **couleur**. La règle commune à tous les écrans : **la couleur de
l'activité dominante en aplat, la deuxième activité en bande de 3 à 6 px,
l'icône toujours là.**

| Activité | Clé (`cssKey`) | Token | Défaut |
|---|---|---|---|
| Salle de sport | `gym` | `--color-activity-gym` | `#bd1f44` carmin |
| Course à pied | `run` | `--color-activity-run` | `#aa5300` ocre |
| Natation | `swim` | `--color-activity-swim` | `#006bbb` bleu |
| Cyclisme | `bike` | `--color-activity-bike` | `#7945ab` violet |
| Mobilité | `mobility` | `--color-activity-mobility` | `#007979` sarcelle |
| Autre | `other` | `--color-activity-other` | `#5c5c56` gris d'encre |

Chaque activité a trois tokens : l'aplat, son voile `-tint` (12 % sur blanc :
puce, fond d'icône) et `-text` (la teinte, lisible sur papier). Ce qui s'écrit
sur l'aplat passe par `--color-on-activity` / `--color-on-activity-muted`, et ce
qui le fonce (rangée de statut, hachures, survol) par
`color-mix(… var(--act) N%, var(--color-shade))`.

**Pourquoi ces teintes.** Elles portent du **texte blanc** de 10 à 12 px : chacune
tient au moins 5,2:1 avec le blanc. La salle est tirée vers le carmin pour ne pas
se confondre avec l'accent `#d8261e`, qui garde son sens (action, « aujourd'hui »,
échec). Le gris « Autre » est volontairement le moins voyant.

**Les classes porteuses, seule entrée côté composant.** Aucun composant ne lit
`--color-activity-*` directement. Le macro `activity.surface(activities)`
(`components/_activity.html.twig`) rend `kd-act--{dominante} kd-act2--{deuxième}`,
qui posent `--act`, `--act-tint`, `--act-text` et `--act2` ; le composant ne lit
que ces variables (`background: var(--act)`,
`box-shadow: inset 0 -4px 0 var(--act2, transparent)`). `.kd-act--*` remet
`--act2` à `transparent`, pour qu'un élément d'une seule activité niché dans une
séance à deux n'hérite pas de la bande.

**Activité dominante** = celle qui porte le plus d'exercices, à égalité l'ordre
de l'enum (`ActivityType::rankByCount`). `WorkoutMetrics::distinctActivities`
rend les activités dans cet ordre, et l'historique (`TrainingHistory`) départage
avec la même fonction : une séance ne change pas de couleur d'un écran à l'autre.

| Écran | Rendu |
|---|---|
| Calendrier (`_cal_event`) | carte entière en aplat, bande 4 px ; le statut passe par l'icône du bouton de statut sur une rangée foncée (82 %), la manquée se hachure, la faite prend une coche devant son titre (jamais un barré, qui se lit « annulé ») ; tout ce qui s'écrit sur l'aplat (coche, ressenti) passe au blanc ; le retard devient un contour pointillé rouge. Une séance sans activité garde la pastille neutre à filet de statut. Légende des six couleurs au-dessus de la grille. |
| Hero de séance | l'aplat encre devient l'aplat d'activité, bande 6 px. Le hero redéfinit **localement** les tokens « sur encre » (`--color-on-ink*`, `--color-primary-on-ink`) plutôt que de doubler ses règles. |
| Bibliothèques | filet gauche + pastille d'icône pleine (icône de la dominante). Les cartes de plan restent neutres : un plan mélange les activités. |
| Trame de plan | consultation : séances en aplat, bande 3 px. Éditeur : filet gauche seulement (kebab, survol et glisser-déposer vivent sur la case). |
| Badge d'activité | plein, texte et icône blancs. |
| Statistiques, progression, compositeur | barres, points et codes à la couleur. |

**Personnalisation par le lecteur.** Dans `/profile/settings` (section
Affichage), chaque activité prend une des huit pastilles
(`ActivityPalette::SWATCHES`) ou une couleur libre. `User.activityColors` ne
garde que les **écarts** au défaut ; `ActivityPalette::cssOverrides()` les rend
en `<style data-turbo-track="dynamic">:root{…}</style>` dans `base.html.twig`,
après la feuille de style. C'est un réglage **du lecteur**, comme la silhouette :
un coach voit ses couleurs chez son athlète, un anonyme voit le défaut.
Trois invariants :
- **Plancher AA** : une couleur sous 4,5:1 avec le blanc est refusée par le
  formulaire, et ignorée si elle se trouvait en base. Une couleur illisible ne
  s'affiche jamais.
- **Le défaut vit deux fois**, `ActivityPalette::DEFAULTS` et les primitives
  `--kd-act-*` : `ActivityPaletteTest` vérifie qu'elles sont égales.
- **Inline, pas une route CSS** : le bloc voyage avec la page dans le cache hors
  ligne du service worker. `dynamic` fait retirer le bloc par Turbo Drive quand
  la page suivante n'en a plus (retour au défaut).

### Régions anatomiques
`TargetRegion` regroupe les 17 `TargetArea` en quatre grands ensembles, qui se
mappent un pour un sur l'échelle catégorielle via `TargetRegion::rank()`.
Ventiler les 17 zones donnerait une barre empilée illisible.

| Région | Rang |
|---|---|
| Bas du corps | 1 |
| Haut du corps | 2 |
| Tronc | 3 |
| Corps entier | 4 |

### Carte musculaire — trois paliers de charge

La silhouette du compositeur (`components/_body_map.html.twig`) teinte les zones
travaillées par une séance. **C'est du rouge, et ce n'en est pas une entorse** :
le dessin code une **intensité**, l'un des trois sens autorisés de l'accent. Il
ne code pas une catégorie — les zones ne se comparent pas entre elles par nature,
elles se comparent par volume.

| Palier | Token | Valeur | Sens |
|---|---|---|---|
| Au repos | `--color-fill` | `#f3f3f1` | non travaillée |
| 1 | `--color-bodymap-1` | `#fbe9e8` | touchée |
| 2 | `--color-bodymap-2` | `#cb7672` | chargée |
| 3 | `--color-bodymap-3` | `#a81a14` | le plus chargé de la séance |

Le palier est **relatif à la séance** (tiers du maximum, `BodyLoad::levelOf`), pas
un barème absolu : la carte répond à « où ai-je chargé », pas à « est-ce
beaucoup ». Un seuil fixe dirait la même chose d'une séance de dix séries et
d'une de quarante.

Trois nuances d'une même teinte ne se départagent pas d'un regard, et un
daltonien n'y verra pas trois valeurs. La règle qui rend le dessin acceptable est
donc absolue : **toute information de la carte est reprise chiffrée dans la
légende** (zone, séries, part), y compris ce qui ne se peint pas — les séries
« corps entier », qui allumeraient toute la silhouette, et celles d'un exercice
sans zone déclarée, qui n'ont personne à colorier. C'est ce qui autorise le
palier 1 à rester très pâle, et c'est pourquoi le `<svg>` est `aria-hidden` : le
faire lire deux fois n'aiderait personne.

Les formes inertes (cheveux, tête, cou, mains, pieds) sont **hors de l'échelle et
le disent** : l'encre pour la chevelure, le papier pour le reste, jamais le gris
du repos — un crâne de la couleur d'un pectoral inactif se lirait comme une zone
qu'on aurait oublié de travailler.

Les mêmes trois valeurs vivent côté mobile (`colors.bodymap*`), servies par
`app:tokens:export` puis `npm run sync:tokens`.

### Groupes musculaires — l'exception colorée

**Avec la palette d'activité, c'est la seule teinte hors accent, et elle est
bornée à un écran : `/profile/history`.** À lire comme telle : ailleurs, une
catégorie autre qu'une activité passe par `--color-cat-1..4`, sans discussion.

Pourquoi elle existe. Cette page code cinq groupes d'entraînement (`MuscleGroup` :
jambes, pectoraux, dos, bras, autres) sur des **pastilles de 6 px**, jusqu'à cinq
par case, dans une grille de douze mois. L'échelle catégorielle n'a que quatre
nuances, et cinq gris de 6 px ne se distinguent pas à la volée — ce qui rendrait
le code couleur inutile, donc la page avec.

Pourquoi ces teintes-là. Des encres désaturées, qui cohabitent avec le papier
froid et **restent à distance du rouge d'accent** : celui-ci garde son sens
(action primaire, intensité, échec) et n'entre jamais dans cette échelle. Comme
l'échelle catégorielle, elles ne portent **jamais de texte** — aplats de pastille
et carrés de légende, rien d'autre.

| Groupe | Token | Valeur | Classe utilitaire |
|---|---|---|---|
| Jambes | `--color-muscle-legs` | `#1d4e7a` | `.kd-muscle--legs` |
| Pectoraux | `--color-muscle-chest` | `#a8632a` | `.kd-muscle--chest` |
| Dos | `--color-muscle-back` | `#2f6b4f` | `.kd-muscle--back` |
| Bras | `--color-muscle-arms` | `#6b3b6e` | `.kd-muscle--arms` |
| Autres | `--color-muscle-other` | `#7a7a73` | `.kd-muscle--other` |

À ne pas confondre avec les **régions anatomiques** ci-dessus : `MuscleGroup` et
`TargetRegion` regroupent les mêmes 17 zones, mais répondent à deux questions
différentes. `TargetRegion` dit « où part mon volume » (quatre parts qui se
comparent sur une barre empilée, d'où le rang de gris) ; `MuscleGroup` dit
« qu'est-ce que j'ai travaillé ce jour-là » (une étiquette qu'on reconnaît, où
« haut du corps » ne dirait rien).

Deux marques complètent l'échelle **sans consommer de couleur** :
`.kd-histdot--bare`, un simple contour, pour une séance de salle qui a bien eu
lieu mais n'a rien de logué (l'historique d'avant Kadens Live) ; et l'**icône
d'activité** pour l'endurance, dont le réalisé ne s'écrit jamais — une sortie
course se dit par ses empreintes, pas par une teinte de plus.

### Types de série détaillée
Alignés sur l'enum `SetType`, rendus par `components/_set_type.html.twig` en
pastille sigle carrée : `W` échauffement, `D` dégressive, `F` à l'échec, `DS`
drop set. `NORMAL` n'affiche rien.

Deux axes seulement, contre quatre teintes auparavant : l'**encre** pour ce qui
structure la série, le **rouge** pour ce qui la pousse ; le **plein** pour le
travail effectif, le **contour** pour ce qui n'en est pas (échauffement) ou n'en
est qu'une prolongation (drop set). La lettre identifie, la couleur tranche.

| Type | Sigle | Rendu | Token |
|---|---|---|---|
| `WARMUP` | `W` | contour encre | `--color-set-warmup` |
| `DEGRESSIVE` | `D` | encre plein | `--color-set-degressive` |
| `TO_FAILURE` | `F` | rouge plein | `--color-set-failure` |
| `DROP_SET` | `DS` | contour rouge | `--color-set-dropset` |

### Statuts prévu / réalisé
Alignés sur `ScheduledStatus`. Sémantiques, donc distincts de l'échelle
catégorielle. Le rouge de `MISSED` est cohérent avec son usage « écart, échec ».
Ce sont des tokens **dédiés** : les employer ne consomme pas le budget « une
seule couleur » de la règle 2 — la marque « séance manquée » du hero en vit, et
l'accent rouge reste disponible pour l'exercice sauté du réalisé.

| Token | Valeur | Statut |
|---|---|---|
| `--color-status-done` | `#006d14` | `DONE` — fait |
| `--color-status-planned` | `#8a8a82` | `PLANNED` — prévu |
| `--color-status-missed` | `#d8261e` | `MISSED` — manqué |

### Succès
Un geste qui a réussi (« Exercice créé. », « Séance déplacée. ») se dit en
**vert**, dérivé du statut « fait ». Le rouge reste à l'échec : un message
rose se lisait comme une erreur (#87). C'est un token dédié, au même titre que
les statuts, et il ne sert qu'aux retours de réussite (`.kd-flash` par défaut).

| Token | Valeur | Rôle | Contraste |
|---|---|---|---|
| `--color-success` | `#006d14` | texte, icône et filet (22 %) | 5,7:1 sur son fond |
| `--color-success-tint` | `#e8f2ea` | fond teinté (9 % du vert sur blanc) | — |

De nuit : `#45a35a` sur `#13281a`, 4,9:1 (§10).

---

## 3. Typographie

Trois familles, chacune avec un rôle strict.

| Token | Famille | Rôle |
|---|---|---|
| `--font-display` | Barlow Condensed | titres, boutons, onglets, gros chiffres |
| `--font-body` | Barlow | corps de texte, **noms saisis par l'utilisateur** |
| `--font-mono` | IBM Plex Mono | eyebrows capitales, méta, badges, valeurs |

**Règle de casse, non négociable :** le condensé en capitales est réservé aux
**libellés de structure** (titre de page, titre de carte, rôle de bloc, bouton,
onglet). Un contenu saisi — nom d'exercice, de séance, de plan, d'athlète,
intitulé d'objectif — reste en **Barlow, casse normale**. Barlow Condensed en
capitales sur un nom propre devient illisible.

Échelle de référence :

- Titre de page : `800`, `clamp(34px, 6vw, 52px)`, `line-height .92`, uppercase
- Titre de séance (hero) : `800`, `clamp(40px, 8vw, 84px)`, `line-height .88`
- Titre de carte / section : `700 19px` display, `letter-spacing .04em`, uppercase
- Rôle de bloc : `700 22px` display, uppercase
- Valeur de KPI : `800 40px` display, `font-variant-numeric: tabular-nums`
- Bouton / onglet : `700 15px` display, `letter-spacing .1em`, uppercase
- Corps : `400–600 14–16px` body
- Label mono capitale : `600 10–11px` mono, `letter-spacing .06`–`.16em`

Les gros chiffres portent tous `font-variant-numeric: tabular-nums` : sans ça,
une valeur qui change de largeur fait sauter la mise en page.

### Chargement des polices
**Self-hostées** (offline-first, aucune dépendance Google Fonts). Les `woff2`
sont dans `assets/fonts/` (subsets latin + latin-ext), les `@font-face` dans
`assets/styles/fonts.css`, importé par `app.css` et chargé via AssetMapper (les
`url()` sont réécrites vers les chemins digestés).

> Régénération : [`tools/fetch-fonts.sh`](../tools/fetch-fonts.sh). Les familles
> et graisses vivent dans le tableau `FAMILIES` en tête du script — c'est la
> seule chose à modifier. `fonts.css` est **généré**, ne jamais l'éditer à la
> main.

Le même script dépose un `.ttf` par famille et par graisse dans `public/fonts/` :
`expo-font` ne lit pas le `woff2`. Ces fichiers ne servent **pas** au web — ils
sont publiés pour l'app mobile, comme `design-tokens.json` (cf. §9).

---

## 4. Formes, espacements

- **Rayons : aucun.** Tous les `--kd-radius-*` valent `0`. Les noms subsistent
  pour que `components.css` n'ait pas à être réécrit ; ne pas les supprimer.
- **Ombres : aucune.** `--shadow-card` et `--shadow-accent` valent `none`. Un
  élément **flottant** (modale, panneau de menu, popover) se détache par un
  contour `1px solid var(--color-text)`, jamais par une élévation simulée.
- **Espacements** : échelle `--kd-space-*` en base 4px.
- **Ordre des feuilles** (`app.css`) : `tokens` → `fonts` → `base` →
  `components`. `base.css` porte des défauts surchargeables, jamais l'inverse.

---

## 5. Responsive

### Trois paliers, et rien d'autre

| Palier | Cible | Ce qui bascule |
|---|---|---|
| `560px` | téléphone | une colonne, nav en barre basse, calendrier en agenda vertical (bilan et légende repliés, actions secondaires réduites à l'icône, jours sans séance du mois masqués), filtres d'index repliés |
| `900px` | tablette | bibliothèque/palette des éditeurs en **feuille** (`kd-libsheet`), nav condensée, repères de hero sous le titre |
| `1200px` | petit portable | palette de l'éditeur de trame sous la grille |

> **Ils ne peuvent pas être tokenisés.** `@media` n'accepte pas `var()`, et le
> projet n'a pas d'étape de build CSS (AssetMapper, pas de PostCSS). C'est une
> convention documentée, à tenir à la main. Avant d'ajouter une valeur, vérifier
> qu'aucun des trois paliers ne fait l'affaire — la dispersion précédente (neuf
> valeurs entre 480 et 1100) rendait le comportement imprévisible.

### Règles
- Approche **desktop-first** assumée : uniquement des `max-width`.
- Préférer une valeur fluide à un point de rupture quand c'est possible :
  `clamp()` pour la typographie, `min()` pour les gouttières.
- **Gotcha** : `.kd-page` a des gouttières fluides
  (`min(var(--kd-space-8), 4vw)`). Tout élément qui mord dessus par marge
  négative — le hero de séance — doit reprendre **exactement** la même
  expression, sinon un liseré de fond apparaît sur les côtés.
- Un contenu large (tableau, grille, diagramme) défile dans **son propre**
  conteneur `overflow-x: auto`. La page ne défile jamais horizontalement.
- **Piège `backdrop-filter`** : une valeur autre que `none` fait de l'élément le
  bloc conteneur de ses descendants en `position: fixed` **et** crée un contexte
  d'empilement. Un enfant `position: fixed` se cale alors sur lui, pas sur le
  viewport. C'est ce qui a rendu toute la navigation mobile inutilisable :
  `.kd-nav`, enfant de `.kd-header`, se posait sur une boîte de 52px de haut et
  recouvrait l'avatar. Le flou est neutralisé sous 560px — ne pas le réintroduire.
- **Piège de cascade — où écrire une surcharge responsive.** Une `@media`
  **n'ajoute aucune spécificité**. Une surcharge écrite *avant* la règle de base
  du composant qu'elle vise est donc annulée par cette règle de base, qui gagne
  en étant simplement plus loin dans la feuille. Le bloc `@media (max-width:
  560px)` de la section header a fait exactement ça : son dégagement de
  `.kd-page` était écrasé par le raccourci `padding` de la section « Mise en
  page », et son `bottom: var(--kd-navbar-h)` sur `.kd-editform__bar` par le
  `bottom: 0` du composant, 6 500 lignes plus bas. Résultat, fin de page et
  bouton « Enregistrer » sous la barre de nav, alors que le CSS *semblait* les
  traiter. **Règle : une surcharge responsive vit avec son composant, après sa
  définition** — jamais regroupée par palier en tête de feuille. Le bloc du
  header ne garde que ce qu'il définit lui-même (`.kd-header`, `.kd-nav`,
  `--kd-navbar-h`).
- **Hauteur de la barre basse** : une seule source, `--kd-navbar-h`, déclarée dans
  le palier 560px. Toute barre collante posée au-dessus s'en sert, et
  `.kd-page` s'en sert pour dégager sa fin de page — la barre est `fixed`, elle
  ne pousse rien. La variable compte l'`env(safe-area-inset-bottom)` que la barre
  prend en padding : c'est la **place occupée**, pas la hauteur du dessin.
- **Rien d'important ne dépend d'un survol.** Le survol ne fait qu'accélérer un
  chemin qui existe au clic. Les contrôles révélés au survol restent visibles en
  retrait sous `@media (hover: none)`, et un aperçu en `popover="manual"` doit se
  garder derrière `(hover: hover) and (pointer: fine)` : un tap émet un
  `mouseenter` synthétique sans `mouseleave`, le panneau resterait collé.
- **La feuille des éditeurs est un mécanisme unique : `kd-libsheet`.** Le
  compositeur de séance et l'éditeur de trame partagent `.kd-composer__lib` ; sous
  900px, le conteneur des deux volets porte `kd-libsheet` et son contrôleur y pose
  `kd-libsheet--open` (voile `.kd-composer__scrim`, `.kd-noscroll` sur `<body>`).
  Ne pas reporter ces règles sur une portée par écran : c'est le même geste, il
  n'a qu'une définition. Ce qui reste propre à un éditeur (rayon de la colonne,
  zone de dépôt) garde sa portée à lui (`kd-composer--sheet`, `.kd-planeditor`).
- **Un conteneur d'éditeur ne clippe jamais son débordement.** Les menus kebab de
  lignes sont des calques absolus qui sortent par le bas : `overflow: hidden` ou
  `clip` sur `.kd-cblock` ou `.kd-planeditor` les ampute, et aucun `z-index` ne
  rattrape ça. Le rayon se porte alors sur les enfants de bord.

---

## 6. Accessibilité

Le socle vit dans [`assets/styles/base.css`](../assets/styles/base.css).

- **`<meta name="viewport">`** dans `base.html.twig`. Elle a été absente
  longtemps : sans elle, aucune media query ne se déclenche sur téléphone.
- **Lien d'évitement** `.kd-skip` vers `<main id="main">`, visible au focus.
- **`.kd-sr-only`** pour le texte réservé aux lecteurs d'écran. Ne jamais
  masquer un libellé avec `display: none` s'il porte le nom accessible d'un
  contrôle : `display: none` le retire de l'arbre d'accessibilité.
- **`:focus-visible` global** : anneau `2px solid var(--color-text)` +
  `outline-offset: 2px`, inversé sur les aplats encre. Ne jamais poser
  `outline: none` sans remplacement au moins aussi contrasté (WCAG 1.4.11 exige
  3:1 — l'ancien halo teinté ne les tenait pas).
- **`prefers-reduced-motion: reduce`** neutralise transitions et animations.
- **Cibles tactiles** : sous `@media (pointer: coarse)`, plancher de 44×44 px.
- **Sémantique native d'abord** : `<details>` pour les accordéons et les menus,
  `<dialog>` pour les modales, `<table>` pour les données tabulaires. On y gagne
  gratuitement le clavier, l'échappement et le repli sans JS.
- **Amélioration progressive** : les onglets rendent **tous** les panneaux côté
  serveur, chacun précédé de son titre. Le contrôleur `tabs` révèle la barre
  (rendue `hidden`), masque les titres et pose l'ARIA. Sans JS, la page reste
  complète et imprimable.
- **Impression** : `base.css` force l'ouverture des `<details>` et des panneaux
  d'onglets masqués.

---

## 7. Patterns de composants

Classes `.kd-*` dans `assets/styles/components.css`.

### Transverses
- **Carte** (`.kd-card`) : `--color-surface-raised`, filet `1px`, en-tête séparé
  par `--color-divider`.
- **Boutons** (`.kd-btn`) : display 700 15px, uppercase, `letter-spacing .1em`.
  `--primary` (aplat rouge), `--secondary` (contour encre, s'inverse au survol),
  `--ghost`, `--onink` (variante sur aplat encre), `--sm`, `--block`, `--danger`.
- **Badge** (`.kd-badge`) : mono capitales, contour `1px`, transparent. Le
  badge d'activité (`.kd-badge--act`, macro `activity.badge()`) est plein, à la
  couleur de l'activité, texte et icône blancs.
- **Menu de compte** (`.kd-usermenu`) et **kebab** (`.kd-kebab`) : `<details>`
  natif + contrôleur `dismiss` (clic extérieur, Échap) pour le seul confort.
  Panneau à contour encre.
- **Modale** : `<dialog>` natif, contour encre.
- **Message flash** (`.kd-flash`) : succès par défaut, sur `--color-success-tint`
  (§2, Succès) ; `--error` en rouge du « manqué ». Les deux portent une icône,
  pour ne pas reposer sur la seule couleur. **Toujours en toast, jamais dans le
  flux (#129)** : `base.html.twig` rend les flashes de toute page dans la pile
  fixe `.kd-toasts` (bas droite, avec la pastille « Enregistré »), via
  `components/_flash_toasts`. Un template ne boucle donc plus sur
  `app.flashes('success'|'error')` : il consommerait le message avant la pile.
  Le succès s'efface après 6 s, l'erreur reste jusqu'à sa croix. Une erreur
  qui commente un formulaire de la page (aperçu de progression) reste, elle, à
  côté de son formulaire : ce n'est pas un flash.
- **Record : la couronne** (`lucide:crown`, classe `.kd-icon--solid`). Seule
  icône peinte **pleine** de l'app : le CSS remplit le tracé importé, le fichier
  reste celui de Lucide. Elle marque un record battu (historique d'exercice,
  « Nouveaux records ») — le trophée garde les classements (« Top charges »),
  qui ne sont pas des records battus. Même couronne sur le mobile.
- **Bonhommes de forme** (`ux_icon('kadens:feeling-1..5')`, `.kd-figure`) : les
  seuls dessins propres à Kadens, figés dans `assets/icons/kadens/` et recopiés
  tels quels par le mobile (`Figure.tsx`). Une posture par cran, d'avachi à bras
  en l'air : c'est la silhouette qui se lit, le visage ne fait que confirmer.

### Page de consultation d'une séance
Composant partagé avec la page publique : `components/_workout_read.html.twig`,
décomposé en `_workout_program`, `_workout_sets_table`, `_workout_analysis`.

- **Hero** (`.kd-wk__hero`) : aplat encre pleine largeur, eyebrow rouge, titre
  condensé, repères en colonnes séparées par des filets. Le bloc `actions` du
  composant accueille la barre du propriétaire — la page publique le laisse
  vide, ce qui garantit qu'aucune commande ne peut y fuiter.
- **Bandeau de KPI** (`.kd-wk__kpis`, `components/_workout_kpis.html.twig`) :
  grille auto-fit, filets verticaux devenant horizontaux sur téléphone. Jauge
  d'intensité à **10 crans**, à l'échelle du RPE, pour éviter toute conversion
  mentale. Le composant sert **le prescrit et le réalisé** (`kd-wk__kpis--logged`)
  — les deux services de métriques rendent la même forme exprès. Une seule tuile
  diffère : le prescrit annonce ses enchaînements, le réalisé sa durée réelle.
- **Onglets** (`.kd-wk__tab`) : filet bas sur l'onglet actif. L'onglet ouvert à
  l'arrivée est **nommé par le serveur** (`data-tabs-default-value`), jamais
  deviné : sur une séance datée il dépend du statut.
- **Bloc en accordéon** (`.kd-block`) : `<details open>`, numéro en gris clair,
  rôle en condensé capitales, résumé mono poussé à droite.
- **Tableau de séries** (`.kd-settable`) : en-tête en aplat encre, série de
  travail ordinaire marquée d'un filet gauche et d'un fond. **Une ligne = une
  série**, y compris quand la saisie est scalaire (`PlanFlattener::setLines`
  déroule « 3 × 15 » en trois lignes) : la répétition est le prix d'une lecture
  identique quel que soit le mode de saisie. Deux colonnes ne s'affichent que si
  elles ont quelque chose à dire : « % de la série la plus lourde » seulement si
  les charges varient (jamais « % du max », lu comme un % du 1RM),
  « Type » seulement si une série est qualifiée. **Largeur plafonnée à 34rem** —
  étiré sur un grand écran, le tableau éloignait les reps de la charge de
  plusieurs centaines de pixels. Sous 560px il se comprime au lieu de défiler :
  un défilement horizontal imbriqué dans une page qui ne défile pas n'a aucun
  repère visuel, on rate des colonnes sans savoir qu'elles existent.
- **Tableau de séries en comparaison** (`.kd-settable--compared`) : le **même**
  composant, un paramètre de plus. Trois colonnes — Série / Prévu / Réalisé — et
  la charge rejoint sa cellule d'effort (« 8 × 80 kg » se lit d'un bloc, et c'est
  ce qu'on compare) ; le pourcentage cède sa largeur. La colonne « Prévu » tombe
  quand rien n'était prescrit en face (séance libre, exercice hors programme) :
  une colonne de tirets ne dit rien. Plafond porté à **42rem**, deux des trois
  colonnes portant une valeur composée.
- **Écart prévu vs réalisé** (`.kd-dev`, `components/_log_deviation.html.twig`) :
  pastille sigle + libellé sur une ligne d'exercice, **pictogramme seul** dans une
  cellule de série (un libellé par ligne noierait les valeurs qu'on est venu
  comparer ; le libellé reste au `title`/`aria-label`). **Tout à l'encre** : un
  écart est de l'information, pas un échec. Une seule sortie de rouge,
  `.kd-dev--skipped`, la seule ligne où l'athlète déclare avoir renoncé. `HELD`
  n'affiche rien du tout.
- **Prescrit atténué** (`.kd-exrow--logged`, `.kd-setrow__planned`) : dès qu'un
  réalisé existe, les *paramètres* prescrits passent à l'encre faible — ils
  cessent d'être ce qu'on lit en premier sans cesser d'être lisibles. Le **nom**
  de l'exercice ne s'atténue jamais : ce n'est pas un paramètre, c'est le sujet.
  Piège de cascade à ne pas réintroduire : `.kd-setrow--normal td` remet l'encre
  pleine sur toutes ses cellules, d'où la reprise explicite de
  `.kd-setrow__planned` — sans elle, la série de travail serait la seule dont le
  prescrit ne s'atténue pas.
- **Séance manquée** (`.kd-wk__missed`) : une marque en clair dans le hero, pas
  seulement une pastille. Une pastille se survole, elle ne se lit pas, et une date
  passée sans réalisé a exactement l'allure d'une séance à venir.
- **Analyse** (`.kd-analysis`) : barre empilée + légende, barres horizontales,
  timeline de durée. Rendu 100 % serveur, aucune bibliothèque de graphiques.

### Ressenti de séance (`components/_rating.html.twig`)
Forme 1-5 et difficulté 1-10, une seule source de rendu : `badge()` pour une
ligne de liste, `tiles()` pour la page d'une séance, `picker()` pour un
formulaire. Libellés lus par `feeling_label()` / `effort_label()`, jamais écrits
dans un template.

- **La difficulté a droit au rouge, la forme non.** La première est de
  l'intensité : un **escalier** de dix marches qui rougit en montant (rampe
  `.kd-step`), le même que la jauge `.kd-wk__gauge` du RPE des séries. La
  seconde est un état : cinq **bonhommes** à l'encre (`.kd-figure`), dessinés
  aussi dans la tuile « Forme ». Maquette Claude Design « Éléments plus
  chaleureux », écrans 2b-2c.
- **Le cran retenu se dit sans inversion.** Forme : le bonhomme et son filet
  passent à l'encre, les autres restent en encre douce — un dessin au trait
  inversé se lirait en négatif. Difficulté : les marches jusqu'au cran
  s'allument, les suivantes s'éteignent (sélecteur de frères `~`), la marche
  retenue prend un filet d'encre.
- **« Difficulté 7/10 », jamais « RPE 7 »** dans un badge : le journal affiche à
  côté le RPE moyen des séries, et les deux se confondraient.
- **Le sélecteur garde de vrais radios** (`.kd-ratingpick`), dessinés par
  `:has(:checked)` : il marche sans JS et au clavier. Un premier choix « — » vaut
  « non renseigné » (le web peut retirer une note, le mobile non). Sous 560 px,
  la forme perd son texte ; l'escalier reste sur **une** ligne — coupé en deux
  rangées, il cesserait d'en être un — et chaque colonne (marche + chiffre, une
  seule cible) compense sa largeur par sa hauteur.

### Page de statistiques (`/profile/stats`)
Même principe que l'analyse d'une séance, à l'échelle d'une fenêtre de temps :
aucun graphique dessiné en JS, des `div` proportionnelles dont les hauteurs
arrivent **déjà calculées** du service (le template ne fait pas d'arithmétique
de mise à l'échelle). Elle réutilise tel quel `.kd-stack`, `.kd-legend`,
`.kd-obar`, `.kd-actbar`, `.kd-prog__bars`, `.kd-metric` et `.kd-profile__tile`
— une barre inventée pour l'occasion aurait fini par diverger de celle qui
affiche déjà la même donnée ailleurs.

- **Rubriques** (`.kd-stattabs`, `.kd-stattab`, `profile/_stats_tabs.html.twig`) :
  vue d'ensemble / salle / endurance / ressenti, en **liens** `?tab=` et non par le
  contrôleur `tabs`. La fenêtre recharge déjà la page : des onglets côté client
  retomberaient sur le premier à chaque changement de fenêtre. Chaque onglet
  reconduit la fenêtre, le sélecteur de fenêtre reconduit l'onglet (paramètre
  `tab` de `_stats_range`, absent pour le journal). Dessin des onglets de séance
  (filet bas sous l'actif), pas de l'aplat encre du sélecteur : on change de
  rubrique, pas de période. Une rubrique ne filtre aucun chiffre, elle choisit
  les blocs rendus d'un même agrégat.
- **Sélecteur de fenêtre** (`.kd-rangepick`, `.kd-rangetab`) : trois **liens**
  (4 semaines / 6 mois / tout) plus un `<select>` de mois dans un formulaire
  **GET**. Jamais de fragment rechargé — la page reste auto-suffisante, donc
  cachable hors ligne, et chaque fenêtre a son URL partageable. L'onglet actif
  est en **aplat encre**, pas en rouge : c'est un état, pas une action.
- **Classement** (`.kd-ranklist`) : rang en mono, nom d'exercice en Barlow casse
  normale (contenu saisi, cf. §3), valeur en mono. Le seul rouge de la page est
  la flèche d'un record battu — de l'intensité, pas une catégorie.
- **Observance par plan** (`.kd-planbar`) : reprend `.kd-obar`, la même barre
  faite/manquée/prévue que la synthèse générale, simplement ventilée.
- **Rampe d'endurance** (`.kd-prog__stack`, `.kd-prog__seg`) : la colonne de
  `.kd-prog__bars`, empilée par sport. Hauteur de la pile et part de chaque
  segment (`flex`) sont des données calculées en PHP ; la couleur ne vient que
  de `--act` (`kd-act--*`), donc de la palette du lecteur. Légende en
  `.kd-legend__key--act`, comme au calendrier.
- **Temps en zones** (`components/_zonebars.html.twig`) : une seule barre de
  zones, partagée par la page d'une séance et l'onglet Endurance
  (`ZoneBreakdown::shares()`). Le rouge n'y touche que Z4-Z5 : de l'intensité.
- **Ressenti** (onglet `feeling`) : deux rampes `.kd-prog__bars` à **l'échelle
  absolue** de leur axe (forme sur 5, difficulté sur 10), pas au maximum de la
  fenêtre — un ressenti a ses bornes. La forme est à l'encre
  (`.kd-feelbar--feel`), la difficulté au rouge (`.kd-feelbar--rpe`) : c'est de
  l'intensité. Répartition de la forme en `.kd-stack` dégradé d'encre, dernier
  cran en `.kd-cat--outline`.
- **Rampe de volume** (`.kd-statbars`) : le graphique **déborde** dans son
  propre conteneur `overflow-x` plutôt que de se comprimer — vingt-quatre barres
  de trois pixels ne se lisent pas, et le `body` ne défile jamais
  horizontalement (§5). Doublée d'un tableau `.kd-sr-only` : une barre
  proportionnelle n'a rien à dire à un lecteur d'écran.

### Page d'historique (`/profile/history`)
Tous les mois d'un coup, du plus récent au plus ancien, en cases compactes —
là où `/profile/stats` répond toujours d'une **fenêtre** choisie, celle-ci
répond de l'étendue complète et n'a donc aucun paramètre d'URL.

- **Points d'entrée** : le profil, les statistiques et l'en-tête du calendrier
  (mois et semaine). Depuis le calendrier, le lien porte `?from=cal-month-…` /
  `cal-week-…` et le retour de la page repart à la vue quittée
  (`_backlink`, repli sur le profil). Seul paramètre lu, et il ne change pas le
  contenu : c'est pour ça que `from` sort de la clé de cache du service worker.

- **Grille de mois** (`.kd-histmonths`) : trois de front, deux sous 1200, un
  sous 900. La grille de sept colonnes est **conservée à toutes les largeurs**,
  contrairement au calendrier de planification qui bascule en agenda vertical
  sous 560 : ici la case ne porte rien à lire, seulement des points, et la forme
  du mois **est** l'information.
- **Case** (`.kd-histday`) : un numéro en mono, puis **une ligne par séance**.
  `min-height` fixe la case vide, rien ne plafonne la case pleine : deux séances
  le même jour font deux lignes, pas un compteur. Volontairement distincte de
  `.kd-calday` (116 px, grille en `min-width: 720px` qui défile en travers) —
  douze mois d'affilée imposent le compact et **zéro débordement horizontal**.
- **Séance** (`.kd-histsess`) : un **lien** vers `app_scheduled_workout_show`.
  C'est ce qui sépare cette vue d'une carte de chaleur — on vient y retrouver
  une séance, pas lire une densité. Survol et focus en aplat encre.
- **Deux codes, deux questions.** La **couleur** (`.kd-histdot` +
  `.kd-muscle--*`) dit les groupes musculaires travaillés ; elle vient du
  réalisé, donc seule la salle en porte. Jusqu'à cinq pastilles, qui passent à
  la ligne, triées par volume décroissant — la première se lit comme le thème du
  jour. L'**icône** (`.kd-histsess--endurance`) dit la nature de la séance, et
  c'est elle qui rend une sortie course, vélo ou natation visible là où elle
  n'aurait qu'une case creuse. Sur cet écran, la couleur est déjà prise par les
  groupes musculaires : l'activité y reste portée par l'icône seule, sans sa
  couleur de palette, pour ne pas faire coexister deux codes colorés.
- **Décompte par nature** (`.kd-metric`, en tête de page) : chaque séance
  comptée **une fois**, sous son activité dominante, donc la somme vaut le total
  affiché. À ne pas confondre avec la répartition de `/profile/stats`, qui compte
  une séance dans **chacune** de ses activités : deux questions différentes, deux
  chiffres qui peuvent diverger sans se contredire, d'où deux libellés distincts.
- **Légende collante** (`.kd-histlegend`, `position: sticky`) : la page est
  longue, et un code qu'il faut remonter chercher n'en est pas un. CSS pur, rien
  à câbler ; elle redevient statique sous 560, où elle mangerait trop de haut.
- **Mois vide** (`.kd-histmonth--empty`) : conservé, jamais masqué — un trou est
  une information, comme les périodes creuses de la rampe de volume — mais
  estompé pour laisser les mois pleins accrocher l'œil.
- **Accessibilité** : seules les cases qui portent quelque chose s'annoncent, en
  une phrase complète (`aria-label` : date, séances, groupes). Les autres sont
  `aria-hidden` — trente et un jours égrenés un à un sont du bruit, pas de
  l'information.

---

## 8. Règles

1. **Jamais de couleur/typo en dur** dans un template ou un composant. Toujours
   via un token sémantique (`--color-*`, `--font-*`).
2. **La couleur porte du sens.** Le rouge est réservé aux actions primaires, à
   l'intensité et à l'échec. Les **activités** ont leur palette
   (`--color-activity-*`, personnalisable par le lecteur, plancher AA sous texte
   blanc), consommée uniquement via les classes porteuses `kd-act--*` (cf. §2).
   Toute autre catégorie (région, rôle de bloc) se code par son rang dans
   `--color-cat-*`, pas par une teinte inventée. **Une exception, bornée à
   `/profile/history`** : les cinq groupes musculaires (`--color-muscle-*`) —
   elle ne s'étend à aucun autre écran.
3. **Nouvelle valeur = nouvelle primitive `--kd-*` d'abord**, puis token
   sémantique. On n'expose jamais une primitive directement aux vues.
4. **Le condensé capitales ne touche pas au contenu saisi** (cf. §3).
5. **Toute évolution se répercute** ici et dans `CLAUDE.md` (§5 Design system).
6. **Une valeur ajoutée à `tokens.css` doit être réexportée** :
   `php bin/console app:tokens:export` (cf. §9). Un test échoue sinon.

---

## 9. Export vers le mobile

L'app Android (Kadens Live) partage cette identité mais ne lit pas de CSS. Les
tokens lui sont donc **publiés**, jamais recopiés :

```
php bin/console app:tokens:export   →   public/design-tokens.json
```

La commande lit `tokens.css`, résout les `var()` et rend `primitives`,
`semantic` et `themes` (§10), dans l'ordre du fichier. Trois choses à savoir :

- Elle **ne traduit pas**. Une pile de polices reste une pile de polices,
  `--color-scrim` reste un `color-mix()`. L'adaptation aux API natives vit dans
  le générateur TypeScript du repo mobile ; ici, on reste fidèle à la source,
  c'est ce qui rend l'export vérifiable.
- Le JSON est **généré et versionné**, comme `fonts.css` : ne jamais l'éditer à
  la main, relancer la commande. `ExportDesignTokensCommandTest` compare le
  fichier versionné à ce que la feuille produit et échoue à la moindre
  divergence.
- Seuls les blocs `:root` et `[data-theme="dark"]` sont lus. Une propriété
  personnalisée posée sur un sélecteur de composant est une variable locale, pas
  un token.

Les polices suivent le même canal : `tools/fetch-fonts.sh` dépose les `.ttf`
dans `public/fonts/` (cf. §3).

Côté mobile, la reprise est symétrique : `npm run sync:tokens` traduit le JSON en
`src/theme/tokens.ts` et `npm run sync:fonts` rapatrie les `.ttf`. C'est là que
vivent les conversions que cette commande refuse de faire — `color-mix()` vers
un `rgba()`, une pile de polices vers une famille, les `px` et les `em` vers des
nombres — et **toute valeur non traduisible arrête la génération**. Deux
conséquences pour qui touche à `tokens.css` : une nouvelle famille de tokens
sémantiques doit être classée côté mobile avant d'y arriver, et un rayon ou une
ombre non nuls demandent une décision explicite (ils sont vérifiés, pas
recopiés). L'échelle typographique, elle, n'est pas tokenisée ici : le mobile la
transpose à la main depuis §3.

---

## 10. Jeu sombre (mobile)

Le mobile a **deux papiers**, le site un seul. Les deux sortent de `tokens.css`.

### Pourquoi il existe, et pourquoi le site ne l'adopte pas

Une séance dure une heure, écran allumé, dans une salle souvent mal éclairée :
c'est le seul contexte de tout Kadens où la question se pose. Le site, lui, se
consulte assis, et l'identité Presse y est du papier — le lui retirer coûterait
une revue de chaque vue pour un besoin que personne n'a exprimé.

Le jeu sombre vit donc sous `[data-theme="dark"]`, un sélecteur qu'**aucun
gabarit ne pose** (`ExportDesignTokensCommandTest` le vérifie par un balayage de
`templates/`, `assets/` et `src/`). Le rendu du site est identique au pixel près.
Le jour où le web voudra le mode sombre, il posera l'attribut : il n'y aura rien
à redéfinir.

### La règle de dérivation

**Ce qui porte du sens ne bouge pas, ce qui porte de la profondeur s'inverse.**

Huit tokens sont donc identiques dans les deux jeux, et leur immobilité est une
décision, pas un oubli :

| Token | Pourquoi |
|---|---|
| `--color-primary` | Le rouge veut dire la même chose sur les deux papiers, et il tient ses 3:1 sur la page nuit. |
| `--color-primary-hover` | Le blanc dessus reste à 7,4:1. L'éclaircir aurait fait passer le libellé du seul bouton qu'on tape sans regarder sous AA. |
| `--color-primary-bright` | Même famille. |
| `--color-on-primary` | Blanc sur l'accent : 4,98:1, inchangé. |
| `--color-set-failure`, `--color-set-dropset` | L'axe rouge des pastilles de série, c'est l'accent. |
| `--color-status-missed` | L'accent, encore. |
| `--color-status-planned` | Gris médian : il tient des deux côtés comme objet graphique. |

Le reste s'inverse, et trois familles demandent plus qu'une inversion mécanique :

- **L'aplat encre** (`--color-surface-ink` et sa suite). Le token ne dit pas
  « noir », il dit « la surface de contraste maximal contre la page » : de nuit
  c'est un aplat **clair**, et `--color-on-ink` devient l'encre.
- **L'échelle catégorielle** (`--color-cat-1..4`). Son ordre s'inverse aussi :
  « du plus dense au plus clair » se mesure au contraste avec la page, donc le
  plus dense est le presque-blanc.
- **Les deux rouges qui écrivent** échangent leur rôle. `--color-primary-on-tint`
  était le rouge foncé ; il tombe à 2,5:1 sur la page nuit, et c'est
  `--kd-accent-on-ink` (`#f0544c`, commenté « accent lisible sur fond encre »)
  qui prend sa place. `--color-primary-on-ink` fait le trajet inverse.

Trois familles ont dû être choisies plutôt que dérivées : le vert du statut
« fait » (`#006d14` tombe à 2,9:1 sur une surface nuit, et son fond de succès
se retourne comme le rose de l'accent, `#13281a`, où il écrit à 4,9:1), les cinq teintes de
groupe musculaire, qui devaient remonter en luminosité **en gardant leur écart
mutuel** — une pastille de 6 px ne porte que ça — et les six couleurs
d'activité, remontées de la même façon (oklch L 0,72). Sur ces aplats devenus
clairs, `--color-on-activity` passe à l'encre, comme `--color-on-ink`. Les
couleurs personnalisées ne sont pas déclinées ici : le bootstrap les envoie au
mobile (`activityColors`), qui en tire ses thèmes « Kadens » et calcule
lui-même leur version nuit sur la même règle, plancher AA compris. Seul ce
calcul de nuit vit hors de cette feuille. Corollaire : l'échec écrit en
`--color-status-missed-text` et non en `--color-primary-on-tint`, parce que
l'accent du mobile peut ne plus être rouge.

### Le plancher AA vaut sur les deux papiers

`kadens-mobile/src/theme/__tests__/contrast.test.ts` parcourt sa table de couples
encre/fond **deux fois**, une par jeu. Un token dont la validité dépendrait du
thème serait un piège pire que celui dont la validité dépend du fond.

Corollaire pour qui ajoute un token de couleur : **le déclarer dans les deux
blocs**. `app:tokens:export` échoue sinon, avant même que le mobile en entende
parler.
