# Lien de retour contextuel (`?from=`)

Règle résumée dans `CLAUDE.md` §3. Ce document porte le détail et les invariants
à ne pas casser.

**Le retour dit d'où l'on vient, pas où aller (`?from=`).** Une séance s'ouvre
depuis six endroits, dont l'éditeur de plan, où la copie locale `planLocal` est
exclue de la bibliothèque : un retour fixe vers l'index serait faux presque
partout.

## Le mécanisme

L'ancre de contexte est un jeton porté par la query, en trois temps :
`back_to(kind, id)` le pose sur un lien sortant, `back_carry()` le reconduit au
saut suivant (sans quoi la chaîne casse au premier),
`components/_backlink.html.twig` l'affiche. Elle vise le **conteneur d'origine**
(le plan, la vue calendrier), pas l'écran précédent : depuis le compositeur
ouvert via un plan, on repart au plan, sans remonter maillon par maillon.

## Invariants

Le jeton ne porte **jamais d'URL**, seulement un type et une clé
résolus contre une table fermée de routes (`App\Http\BackTarget`, garde-fou
testé) — aucune redirection ouverte n'est possible ; les droits se vérifient
**avant** le libellé, un titre de plan étant privé — de même pour `athlete-<id>`
/ `athlete-log-<id>` / `athlete-cal-<id>-<Y-m-d>`, gardés par la relation
acceptée : l'adresse d'un athlète ne se laisse pas deviner dans la query ; et un
jeton illisible, périmé ou hors droits **n'est pas une erreur**, il se lit comme
une absence et la page retombe sur son retour d'origine.

## Cache hors-ligne

Corollaire côté PWA : `from` est retiré de la clé de cache du service worker
(`cacheKey()` dans `public/sw.js`), sinon le hors-ligne se fragmenterait par
contexte d'entrée — les autres paramètres (`range`, `run`) restent dans la clé,
eux changent le contenu rendu.
