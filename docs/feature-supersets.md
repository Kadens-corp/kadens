# Supersets

Règle résumée dans `CLAUDE.md` §3. Ce document porte le détail et les invariants
à ne pas casser.

**Le superset est une liaison DANS un bloc, pas un bloc.** Un bloc de deux
exercices n'est pas un superset ; un superset, ce sont deux exercices **liés** à
l'intérieur d'un bloc. Un bloc peut donc mélanger des exercices isolés et
plusieurs groupes liés (A1/A2, puis B1/B2/B3).

## Le modèle

Porté par `PrescribedExercise.supersetGroup` (nullable), dont
**`SupersetGrouper` est la seule autorité** : il tient deux invariants — membres
**contigus** en position, groupe d'**au moins deux** membres — et les rétablit
après chaque mutation (`normalize`, appelé par `linkToPrevious` / `detach` /
`settleAfterMove`). Les numéros sont renumérotés 1..n, ils se comparent mais ne
s'interprètent pas ; les libellés A1/A2 sont **dérivés** de l'ordre, jamais
stockés.

## Tours et repos

Le groupe ne porte **ni tours ni repos propres** (le nombre de tours est déjà
dans le `sets` de chaque exercice, `Block.rounds` reste au bloc). **Seul le
repos du dernier membre compte** (la pause avant de reprendre le premier) :
celui des autres est masqué au compositeur, compté zéro par `WorkoutEstimator`
et sorti à `0` par `PlanFlattener` (drapeau `chained`), mais gardé en base. `0`
et non `null` : pour l'app mobile, `null` veut dire « repos par défaut des
réglages », `0` « enchaîner ».

## Conséquences à ne pas casser dans le compositeur

Changer de bloc détache (le numéro n'a de sens
que dans son bloc) ; déposer un exercice **strictement à l'intérieur** d'un
groupe l'y fait entrer ; le DOM du compositeur reste **plat** (SortableJS ne
trie que ses enfants directs), le groupe se dessine au rail de gauche, jamais
par un conteneur.
