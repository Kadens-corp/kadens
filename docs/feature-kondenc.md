# KondenC (#142)

Le récap de l'année, façon Wrapped. Une page, `/kondenc`, chacun la sienne.
Maquette : canvas Claude Design « KondenC, maquette ». Cadrage : l'issue.

**Bêta.** L'édition 2026 est annoncée comme telle partout où elle apparaît
(page, bannières, changelog) : `KondencEdition::$beta`, à lire dans le gabarit
plutôt qu'à réécrire.

## Les pièces

| Pièce | Rôle |
|---|---|
| `KondencWindow` | Quand c'est ouvert et quelle année. La seule écriture de la règle. |
| `KondencInvite` | À qui l'annoncer. Lu par la bannière de l'accueil et par le bootstrap du téléphone. |
| `KondencFactsLoader` | Lit la base, une fois. |
| `KondencBadges` | Les badges de l'année et les titres tenus à la fin. |
| `KondencFacts` | Ce qu'on sait d'une personne sur son année. |
| `KondencCards` | Les cartes, dans l'ordre de `KondencCard`. Pur. |
| `KondencProfiler` | Le profil de l'année. Pur. |
| `KondencEquivalences` | Voitures, trajets, sommets (`data/kondenc/equivalences.json`). |
| `KondencMap` | Le trajet de l'année sur la carte de France. Pur. |
| `KondencVisuals` | Les dessins lourds (corps, carte, silhouettes de badges), lus si leur carte est là. |
| `templates/kondenc/cards/` | Un gabarit par carte, nommé comme son cas de `KondencCard`. |

## Invariants

- **Fenêtre** : du 15 au 31 décembre l'année en cours, en janvier la précédente,
  404 sinon. Heure de Paris. Pas d'archive, rien de figé.
- **`APP_KONDENC`** passe devant : `auto` (la fenêtre), `on` (ouvert toute l'année,
  sur l'année en cours), `off` (fermé). Page, bannières, menu et app suivent. En
  prod, à poser dans `.env.local`. Avec `on` hors fenêtre, la bannière ne s'efface
  pas après lecture : la phase qu'elle suit commence le 15 décembre.
- **Aucune définition propre.** Séances, tonnage, zones, sorties viennent de
  `TrainingStats::over()` ; les records de `SessionRecords` ; l'écart au programme
  de `LogComparator` ; la durée de `LiveDuration`. Le KondenC ne peut pas
  contredire `/profile/stats`.
- **Une carte sans rien à dire n'existe pas.** Pas de « 0 kg » pour un coureur, ni
  de carte endurance sous 10 km.
- **Toute séance faite compte**, même sans log (au contraire des badges).
- **Heures de muscu** : durée active (pauses plafonnées à 30 min), séances de salle
  seulement, dix minutes au moins (une séance cochée d'un coup n'a pas de durée).
  La montre ne compte que l'endurance : une séance de salle qu'elle aurait
  enregistrée serait comptée deux fois.
- **Plus gros progrès** : 1RM estimé, meilleur des deux premières séances contre
  meilleur des deux dernières, quatre séances au moins.
- **Mois creux** : jamais le mois commencé en route, ni celui en cours.
- **Ressenti** : dix séances notées au moins, montre comprise.
- **Badges** : sans rétroactivité, une édition finie avant leur lancement n'en a
  aucun : la carte les annonce à la place. Ensuite elle montre ceux de l'année
  (`KondencBadges`) : gagnés entre le 1er janvier et le 31 décembre, heure de Paris,
  au plus haut niveau de l'année, plus les titres tenus au 31 décembre. Neuf dessins
  au plus, une famille à tour de rôle. Un secret trouvé s'y montre : la page n'est
  lue que par son propriétaire.
- **Visite** : la page appelle `PageVisits::record()`, sauf préchargement Turbo.

## Le profil

Le trait le plus marqué l'emporte. Chaque trait a un seuil (il commence à se voir)
et un plafond (il est caricatural) ; son score est sa position entre les deux, de 0
à 1. Aucun trait au-dessus de son seuil : Le Couteau suisse. Sous dix séances, pas
de carte. La régularité se compte depuis la première séance de l'année.

| Profil | Mesure | Seuil → plafond |
|---|---|---|
| Le Tank | séries chargées à 5 reps ou moins | 35 → 70 % |
| Le Cornet de glace | haut du corps, contre le bas | 70 → 90 % |
| Le T-Rex | bas du corps, contre le haut | 60 → 80 % |
| L'Électron libre | exos hors programme | 25 → 60 % |
| Le Concierge | séances de salle de 1 h 30 ou plus | 50 → 90 % |
| Le Pressé | séances de salle d'une heure ou moins | 70 → 95 % |
| L'Acharné | séries par séance | 25 → 40 |
| Le Fidèle | séries sur les 5 premiers exos | 50 → 80 % |
| Le Touche-à-tout | exos différents | 80 → 140 |
| L'Athlète hybride | part de la moins pratiquée, muscu ou endurance | 35 → 50 % |
| Le Diesel | séances d'endurance | 70 → 95 % |
| L'Interrupteur | mois sous le quart du meilleur | 20 → 60 % |
| Le Métronome | semaines actives | 90 → 100 % |

Les seuils sont des réglages, posés sur peu de comptes : à revoir sur la prod.

Relus pour #151 (1 par muscle principal, 0,5 par secondaire), sur la copie locale
de la base : la part du haut du corps bouge d'un point au plus sur les cinq
années-personnes qui passent les 100 séries attribuées, et aucune ne franchit un
seuil. Le Cornet de glace et le T-Rex gardent donc les leurs. Le total attribué,
lui, baisse de 15 à 20 % : le plancher de 100 demande un peu plus de séries
faites, sans effet sur une année entière.

## L'écran

- **Une seule page, sans AJAX.** Sans JS, les cartes se lisent l'une sous l'autre.
  Le contrôleur `kondenc` n'en montre qu'une, par l'attribut `hidden` : une carte
  qui réapparaît rejoue ses animations CSS toute seule.
- **La durée d'une carte (8 s) n'est écrite que dans `kondenc.css`** : c'est la fin
  de l'animation du segment qui fait avancer. Appui long, bouton pause et onglet
  masqué arrêtent cette animation, donc le défilement. Mouvement réduit : pas
  d'animation, donc rien n'avance seul. Le récap ne se quitte pas seul non plus :
  c'est toucher sa droite qui ferme le KondenC.
- **`--k`** est un pixel de la maquette (390 de large) ramené à l'écran réel, borné
  par la largeur ET la hauteur : la barre d'adresse d'un téléphone fait rapetisser
  la carte au lieu de la faire déborder. Un gros texte se règle sur son nombre de
  signes (`--len`), sans mesure en JS.
- **Tons** : papier, gris ou encre. Deux cartes de suite n'ont jamais le même, même
  quand une carte absente en rapproche deux. Un gabarit de carte ne cite que les
  variables `--kc-*`.
- **`kondenc.css` est chargée par cette page seule**, pas par `app.css`.
- **Exo au poids du corps** : les piles comptent des répétitions, pas des disques.
- **Un tampon par record**, plus serrés quand il y en a beaucoup.

### Sur ordinateur

Les mêmes cartes, un écran chacune, qu'on fait défiler (molette, flèches, espace,
points à droite). Rien n'avance seul.

- **Un seul jeu de gabarits.** Une carte est faite de deux blocs, le texte puis le
  dessin : l'un sur l'autre au téléphone, côte à côte ici. Une section de
  `kondenc.css` les place et redéfinit `--k`.
- **La condition est écrite deux fois**, dans `kondenc.css` et en tête du
  contrôleur : à partir de 1024 px de large, en paysage. Une tablette debout garde
  les stories. Changer l'une sans l'autre casse la page.
- **Les animations attendent en pause** que l'écran soit là. Une carte entièrement
  sortie est rembobinée (contenu retiré puis remis), donc rejouée au retour.
- « Sortie » veut dire moins de 1 % visible, pas `isIntersecting` : la carte voisine
  touche le bord de l'écran, et le navigateur la compte comme visible.

## Comment on y arrive

- **Bannière**, sur l'accueil du site et sur l'écran Aujourd'hui du téléphone. Une
  seule règle, `KondencInvite` : fenêtre ouverte, une séance faite au moins, page
  pas encore ouverte. Elle revient en janvier, quand les chiffres sont définitifs.
- **Menu du compte**, tant que la fenêtre est ouverte, lue ou pas.
- Le téléphone reçoit l'annonce dans `GET /api/bootstrap` (`kondenc`, voir
  `api-mobile.md`) et ouvre l'adresse dans le navigateur, ou dans la PWA si elle
  est installée. Pas connecté : la page de connexion ramène au KondenC.
- Pas de changelog sur le site : l'annonce écrite passe par un message programmé
  (`feature-custom-messages.md`).

## Tester (dev)

`/_dev/kondenc` montre son propre KondenC, toute l'année, et n'enregistre pas de
visite. La route n'existe pas en prod.

- `?card=badges` : une seule carte (les valeurs de `KondencCard`).
- `?badges=soon` : la carte qui annonce les badges, même s'ils sont déjà lancés.
- `?date=2027-01-10` : comme si on était ce jour-là.

La bannière a disparu après une vraie visite ? Effacer la ligne `kondenc` de
`page_visit` la ramène.

## Reste à faire

- Les textes drôles, écrits par Antonin.
