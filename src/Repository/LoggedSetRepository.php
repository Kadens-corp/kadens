<?php

namespace App\Repository;

use App\Entity\LoggedSet;
use App\Entity\User;
use App\Enum\SetType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<LoggedSet>
 *
 * @phpstan-type PerfRow array{exerciseId: int, scheduledWorkoutId: int, date: \DateTimeImmutable, setType: SetType, reps: int|null, weightKg: float|null, durationSeconds: int|null, rpe: int|null}
 */
class LoggedSetRepository extends ServiceEntityRepository
{
    /**
     * Au-delà de ce nombre de répétitions, une série ne dit plus rien d'un
     * maximum : Epley extrapole de plus en plus mal, et 30 reps à 20 kg ne font
     * pas un 1RM de 40 kg. La série reste dans la charge max, pas dans le 1RM.
     */
    public const E1RM_MAX_REPS = 12;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LoggedSet::class);
    }

    /**
     * Retrouve une série par son identifiant client. Base de l'idempotence de
     * l'écriture différée : une série rejouée se réécrit au lieu de se dupliquer.
     */
    public function findByUuid(Uuid $uuid): ?LoggedSet
    {
        return $this->findOneBy(['uuid' => $uuid]);
    }

    /**
     * Séries de TRAVAIL de la séance la plus récente où chaque exercice demandé
     * apparaît. UNE requête quel que soit le nombre d'exercices : c'est ce qui
     * rend le bootstrap mobile tenable sur toute une bibliothèque (KL-04).
     *
     * La sélection de « la plus récente » se fait par sous-requête corrélée sur
     * la date planifiée plutôt qu'en remontant tout l'historique pour le trier
     * en PHP : l'historique d'un exercice grossit sans limite, la dernière
     * séance non.
     *
     * @param list<int> $exerciseIds
     *
     * @return list<PerfRow> triées par exercice, puis séance la plus récente
     *                       d'abord, puis ordre d'exécution
     */
    public function findLastWorkingSetsForExercises(User $owner, array $exerciseIds): array
    {
        if ([] === $exerciseIds) {
            return [];
        }

        $qb = $this->workingSetRows($owner, $exerciseIds);

        // Corrélée sur `le.exercise` : la borne est propre à chaque exercice.
        // Une même date peut porter deux séances (matin/soir) : l'appelant
        // départage sur l'identifiant, l'ordre ci-dessous le lui garantit.
        $qb->andWhere(sprintf(
            's.scheduledDate = (SELECT MAX(s2.scheduledDate) %s)',
            $this->correlatedFrom(),
        ));

        return $this->hydrateRows($qb->getQuery()->getArrayResult());
    }

    /**
     * Séries de TRAVAIL portant la charge maximale jamais soulevée sur chaque
     * exercice demandé — le record. Une requête, même logique que ci-dessus.
     *
     * L'échauffement est exclu par construction (workingSetRows) : c'est la
     * règle qu'un mauvais filtre casserait en premier, un échauffement lourd
     * deviendrait un record. Les séries sans charge (poids du corps, série en
     * durée) sont écartées : il n'y a pas de record de charge sans kilos. Et
     * « sans charge » se lit comme dans `unloaded()` — nulle **ou** à zéro : un
     * prescrit posé à 0 kg ne fait pas de 14 pompes un record « 0 kg », qui
     * doublonnerait celui au poids du corps (`findMostRepsUnloaded…`).
     *
     * Plusieurs séries peuvent porter la même charge maximale ; toutes sont
     * renvoyées, c'est à l'appelant de les départager.
     *
     * @param list<int> $exerciseIds
     *
     * @return list<PerfRow>
     */
    public function findBestWorkingSetsForExercises(User $owner, array $exerciseIds): array
    {
        if ([] === $exerciseIds) {
            return [];
        }

        $qb = $this->workingSetRows($owner, $exerciseIds);

        $qb->andWhere('ls.weightKg > 0')
            ->andWhere(sprintf(
                'ls.weightKg = (SELECT MAX(ls2.weightKg) %s)',
                $this->correlatedFrom(),
            ));

        return $this->hydrateRows($qb->getQuery()->getArrayResult());
    }

    /**
     * Séries de TRAVAIL portant la durée maximale jamais tenue sur chaque
     * exercice demandé — le record d'un mouvement qui se compte en secondes
     * (suspension, gainage) et jamais en kilos.
     *
     * Exact pendant de `findBestWorkingSetsForExercises`, au filtre près :
     * `durationSeconds` remplace `weightKg`. Les deux lectures sont séparées
     * parce que la question l'est — « le plus lourd » et « le plus longtemps »
     * ne se départagent pas de la même façon, et une série lestée ET tenue en
     * temps doit pouvoir répondre aux deux.
     *
     * Plusieurs séries peuvent porter la même durée maximale ; toutes sont
     * renvoyées, c'est à l'appelant de les départager.
     *
     * @param list<int> $exerciseIds
     *
     * @return list<PerfRow>
     */
    public function findLongestWorkingSetsForExercises(User $owner, array $exerciseIds): array
    {
        if ([] === $exerciseIds) {
            return [];
        }

        $qb = $this->workingSetRows($owner, $exerciseIds);

        $qb->andWhere('ls.durationSeconds IS NOT NULL')
            ->andWhere(sprintf(
                'ls.durationSeconds = (SELECT MAX(ls2.durationSeconds) %s)',
                $this->correlatedFrom(),
            ));

        return $this->hydrateRows($qb->getQuery()->getArrayResult());
    }

    /**
     * Séries de TRAVAIL portant le plus grand nombre de répétitions jamais
     * enchaînées **au poids du corps** sur chaque exercice demandé — le record
     * d'un mouvement qu'on compte au lieu de le charger (traction, pompe,
     * dips).
     *
     * La charge ajoutée est exclue des deux côtés, requête et sous-requête : 8
     * dips à 15 kg ne disent rien d'un maximum de répétitions, et laisser le
     * MAX les voir viderait le record au lieu de l'écarter (le filtre externe
     * ne trouverait alors aucune série à vide à cette valeur).
     *
     * Plusieurs séries peuvent porter le même maximum ; toutes sont renvoyées,
     * c'est à l'appelant de les départager.
     *
     * @param list<int> $exerciseIds
     *
     * @return list<PerfRow>
     */
    public function findMostRepsUnloadedWorkingSetsForExercises(User $owner, array $exerciseIds): array
    {
        if ([] === $exerciseIds) {
            return [];
        }

        $qb = $this->workingSetRows($owner, $exerciseIds);

        $qb->andWhere('ls.reps IS NOT NULL')
            ->andWhere(self::unloaded('ls'))
            ->andWhere(sprintf(
                'ls.reps = (SELECT MAX(ls2.reps) %s)',
                $this->correlatedFrom(self::unloaded('ls2')),
            ));

        return $this->hydrateRows($qb->getQuery()->getArrayResult());
    }

    /**
     * Séries de TRAVAIL des `limit` dernières séances où un exercice apparaît —
     * la trajectoire que le téléphone affiche sur la fiche d'un exercice
     * (KL-17). Même périmètre que les deux lectures ci-dessus, à dessein : trois
     * chiffres lus sur trois définitions différentes de « ce qui compte » ne se
     * comparent pas.
     *
     * **Deux requêtes, et bornées toutes les deux.** L'historique d'un exercice
     * grossit sans limite : ramener toutes ses séries pour n'en garder que dix
     * séances marcherait la première année. On borne donc d'abord les séances
     * (`setMaxResults` sur des lignes distinctes), puis on lit les séries de
     * celles-là seulement.
     *
     * @return list<PerfRow> séance la plus récente d'abord, puis ordre
     *                       d'exécution
     */
    public function findRecentWorkingSetsForExercise(User $owner, int $exerciseId, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        // `DISTINCT` parce qu'une séance porte plusieurs séries : ce qu'on
        // compte ici, ce sont les séances, pas les lignes.
        $sessions = $this->workingSetScope($owner, [$exerciseId])
            ->select('DISTINCT s.id AS id', 's.scheduledDate AS date')
            ->orderBy('s.scheduledDate', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        if ([] === $sessions) {
            return [];
        }

        $qb = $this->workingSetRows($owner, [$exerciseId])
            ->andWhere('s.id IN (:sessions)')
            ->setParameter('sessions', array_map(static fn (array $row): int => (int) $row['id'], $sessions));

        return $this->hydrateRows($qb->getQuery()->getArrayResult());
    }

    /**
     * Les pics de chaque séance où un exercice a été fait, dans une fenêtre :
     * la matière des courbes de progression de `/exercise/{id}`.
     *
     * **Une requête d'agrégat, une ligne par séance**, quelle que soit la
     * fenêtre : « tout » grossit en nombre de séances, jamais en nombre de
     * séries. Même périmètre que les autres lectures de performance
     * (`workingSetScope()`), sans quoi la courbe et le record ne parleraient
     * pas du même réalisé.
     *
     * Quatre pics, chacun à 0 quand la séance n'a rien à en dire (l'appelant
     * le lit comme une absence) :
     * - `topWeight` : la série de travail la plus lourde ;
     * - `e1rm` : le meilleur 1RM estimé (Epley, `w × (30 + r) / 30`), une
     *   série à une répétition valant sa charge, au-delà de `E1RM_MAX_REPS`
     *   aucune ;
     * - `unloadedReps` : le plus de répétitions **sans charge ajoutée** (même
     *   définition du poids du corps que le record, cf. `unloaded()`) ;
     * - `duration` : la plus longue tenue.
     *
     * Rendu de la plus ancienne à la plus récente : l'ordre d'une courbe.
     *
     * @return list<array{scheduledWorkoutId: int, date: \DateTimeImmutable, topWeight: float, e1rm: float, unloadedReps: int, duration: int}>
     */
    public function sessionPeaksForExercise(User $owner, int $exerciseId, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $qb = $this->workingSetScope($owner, [$exerciseId])
            ->select(
                's.id AS scheduledWorkoutId',
                's.scheduledDate AS date',
                'MAX(CASE WHEN ls.weightKg > 0 THEN ls.weightKg ELSE 0 END) AS topWeight',
                self::bestE1rm('ls').' AS e1rm',
                sprintf('MAX(CASE WHEN %s THEN COALESCE(ls.reps, 0) ELSE 0 END) AS unloadedReps', self::unloaded('ls')),
                'MAX(COALESCE(ls.durationSeconds, 0)) AS duration',
            )
            ->groupBy('s.id')
            ->addGroupBy('s.scheduledDate')
            ->orderBy('s.scheduledDate', 'ASC')
            ->addOrderBy('s.id', 'ASC');

        if (null !== $start) {
            $qb->andWhere('s.scheduledDate >= :windowStart')
                ->setParameter('windowStart', $start, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }

        if (null !== $end) {
            $qb->andWhere('s.scheduledDate <= :windowEnd')
                ->setParameter('windowEnd', $end, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }

        return array_values(array_map(static function (array $row): array {
            $date = $row['date'];

            return [
                'scheduledWorkoutId' => (int) $row['scheduledWorkoutId'],
                'date' => $date instanceof \DateTimeImmutable ? $date : new \DateTimeImmutable((string) $date),
                'topWeight' => (float) $row['topWeight'],
                'e1rm' => (float) $row['e1rm'],
                'unloadedReps' => (int) $row['unloadedReps'],
                'duration' => (int) $row['duration'],
            ];
        }, $qb->getQuery()->getArrayResult()));
    }

    /**
     * Le volume de SALLE réalisé, agrégé par jour de séance : c'est la matière
     * de toutes les statistiques de force de `/profile/stats` — tonnage,
     * séries, durée sous tension, RPE moyen, et la rampe semaine par semaine
     * qu'on en déduit en PHP.
     *
     * **Aucune entité hydratée, une requête, quelle que soit la fenêtre.** C'est
     * ce qui rend « depuis le début » aussi tenable que « quatre semaines » : le
     * résultat grossit en nombre de jours d'entraînement, pas en nombre de
     * séries. L'ancienne lecture, qui remontait tout l'historique de séances
     * fetch-joint pour le sommer en PHP, ne tenait que parce qu'elle n'était
     * appelée qu'une fois.
     *
     * Le RPE revient en somme + effectif plutôt qu'en moyenne : des moyennes de
     * moyennes ne se recomposent pas, et l'appelant a besoin de la moyenne sur
     * la fenêtre entière comme sur chaque semaine.
     *
     * Périmètre : celui de `workingSetScope()` — échauffement exclu, exercice
     * sauté exclu, série non chiffrée exclue (cf. `measured()`), statut de la
     * séance non filtré (le réalisé est un fait dès qu'il est écrit).
     *
     * @return list<array{date: \DateTimeImmutable, sessions: int, workingSets: int, tonnageKg: float, seconds: int, rpeSum: int, rpeCount: int}>
     */
    public function gymTotalsByDateForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $qb = $this->workingSetWindow($owner, $start, $end)
            ->select(
                's.scheduledDate AS date',
                'COUNT(DISTINCT s.id) AS sessions',
                'COUNT(ls.id) AS workingSets',
                'SUM(CASE WHEN ls.reps IS NOT NULL AND ls.weightKg IS NOT NULL THEN ls.reps * ls.weightKg ELSE 0 END) AS tonnage',
                'SUM(COALESCE(ls.durationSeconds, 0)) AS seconds',
                'SUM(COALESCE(ls.rpe, 0)) AS rpeSum',
                'SUM(CASE WHEN ls.rpe IS NOT NULL THEN 1 ELSE 0 END) AS rpeCount',
            )
            ->groupBy('s.scheduledDate')
            ->orderBy('s.scheduledDate', 'ASC');

        return array_values(array_map(static fn (array $row): array => [
            'date' => $row['date'] instanceof \DateTimeImmutable
                ? $row['date']
                : new \DateTimeImmutable((string) $row['date']),
            'sessions' => (int) $row['sessions'],
            'workingSets' => (int) $row['workingSets'],
            'tonnageKg' => (float) $row['tonnage'],
            'seconds' => (int) $row['seconds'],
            'rpeSum' => (int) $row['rpeSum'],
            'rpeCount' => (int) $row['rpeCount'],
        ], $qb->getQuery()->getArrayResult()));
    }

    /**
     * Le même volume, agrégé par exercice : d'où sortent la ventilation par
     * groupe musculaire (l'appelant croise `exerciseId` avec les `targetAreas`
     * de la bibliothèque) et le classement des charges de la fenêtre.
     *
     * **Le regroupement porte sur l'identité, pas sur le libellé.**
     * `LoggedExercise.exerciseName` est un instantané pris pendant la séance :
     * renommer un exercice fait donc coexister plusieurs noms figés pour un
     * même `exercise_id`. Grouper sur le nom scindait l'exercice en autant de
     * lignes qu'il a porté de noms — et comme l'affichage résout le libellé
     * VIVANT, le classement des charges montrait deux fois « Squat à la barre »
     * avec deux maximums différents.
     *
     * Le nom figé reste sélectionné (`MAX()`, un représentant qui ne départage
     * rien) parce qu'il est l'ultime repli : un `LoggedExercise` dont la
     * définition a été supprimée (SET NULL) n'a plus que lui. Ces orphelins
     * sont les seuls à se regrouper par nom — c'est leur seule identité
     * restante — d'où le `CASE` en clé de groupe secondaire, vide (donc neutre)
     * dès que l'exercice existe encore.
     *
     * @return list<array{exerciseId: int|null, name: string, workingSets: int, tonnageKg: float, topWeightKg: float|null, sessions: int}>
     */
    public function gymTotalsByExerciseForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $qb = $this->workingSetWindow($owner, $start, $end)
            ->select(
                'IDENTITY(le.exercise) AS exerciseId',
                'MAX(le.exerciseName) AS name',
                'COUNT(ls.id) AS workingSets',
                'SUM(CASE WHEN ls.reps IS NOT NULL AND ls.weightKg IS NOT NULL THEN ls.reps * ls.weightKg ELSE 0 END) AS tonnage',
                'MAX(ls.weightKg) AS topWeight',
                'COUNT(DISTINCT s.id) AS sessions',
                "CASE WHEN le.exercise IS NULL THEN le.exerciseName ELSE '' END AS HIDDEN orphanName",
            )
            ->groupBy('exerciseId')
            ->addGroupBy('orphanName')
            ->orderBy('workingSets', 'DESC');

        return array_values(array_map(static fn (array $row): array => [
            'exerciseId' => null !== $row['exerciseId'] ? (int) $row['exerciseId'] : null,
            'name' => (string) $row['name'],
            'workingSets' => (int) $row['workingSets'],
            'tonnageKg' => (float) $row['tonnage'],
            'topWeightKg' => null !== $row['topWeight'] ? (float) $row['topWeight'] : null,
            'sessions' => (int) $row['sessions'],
        ], $qb->getQuery()->getArrayResult()));
    }

    /**
     * Le volume de SALLE réalisé, agrégé par **séance datée** : une ligne de
     * journal, un tonnage, des séries, un RPE. C'est la matière de la fiche
     * athlète du coach et du journal complet (`TrainingLog`).
     *
     * À distinguer de `gymTotalsByDateForOwner()`, qui replie par JOUR pour les
     * statistiques : ici deux séances du même jour restent deux lignes, parce
     * qu'on vient lire des séances, pas une densité — et que chacune est un lien.
     *
     * **Aucune entité hydratée, une requête, quelle que soit la fenêtre.**
     *
     * Le RPE revient en somme + effectif, jamais en moyenne : c'est l'appelant
     * qui divise, et une moyenne de moyennes ne se recompose pas.
     *
     * Périmètre : celui de `workingSetWindow()` — échauffement exclu, exercice
     * sauté exclu, série non chiffrée exclue (cf. `measured()`), statut de la
     * séance non filtré. Même règle que `LogMetrics::summary()`, dont ces
     * chiffres sont le pendant SQL : les deux doivent dire la même chose d'une
     * même séance.
     *
     * @return array<int, array{workingSets: int, tonnageKg: float, rpeSum: int, rpeCount: int}> indexé par identifiant de séance datée
     */
    public function gymTotalsByScheduledForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $rows = $this->workingSetWindow($owner, $start, $end)
            ->select(
                's.id AS scheduledId',
                'COUNT(ls.id) AS workingSets',
                'SUM(CASE WHEN ls.reps IS NOT NULL AND ls.weightKg IS NOT NULL THEN ls.reps * ls.weightKg ELSE 0 END) AS tonnage',
                'SUM(COALESCE(ls.rpe, 0)) AS rpeSum',
                'SUM(CASE WHEN ls.rpe IS NOT NULL THEN 1 ELSE 0 END) AS rpeCount',
            )
            ->groupBy('s.id')
            ->getQuery()
            ->getArrayResult();

        $totals = [];
        foreach ($rows as $row) {
            $totals[(int) $row['scheduledId']] = [
                'workingSets' => (int) $row['workingSets'],
                'tonnageKg' => (float) $row['tonnage'],
                'rpeSum' => (int) $row['rpeSum'],
                'rpeCount' => (int) $row['rpeCount'],
            ];
        }

        return $totals;
    }

    /**
     * Le même volume croisé sur les DEUX axes : une séance datée, un exercice,
     * un nombre de séries. C'est ce qui permet de dire « cette séance-là,
     * jambes et dos » — l'appelant croise `exerciseId` avec les `targetAreas` de
     * la bibliothèque, exactement comme pour la ventilation par région, mais
     * sans replier les séances entre elles.
     *
     * **Le groupement porte sur la séance, pas sur le jour**, et ce n'est pas un
     * détail : deux séances le même jour (une salle le matin, une course le
     * soir) doivent rester deux lignes distinctes à l'écran. Replier par date
     * les fondrait en une seule, et il n'y aurait plus rien à cliquer.
     *
     * Volontairement pauvre : ni tonnage, ni charge, ni nom. La question posée
     * est « qu'est-ce qui a été touché », pas « combien ça pesait » — et le
     * nombre de lignes est déjà le produit des deux axes, il n'a pas besoin de
     * porter des colonnes que personne ne lit. Ce que ça coûte reste borné par
     * la pratique réelle (quelques exercices par séance), pas par la profondeur
     * de l'historique.
     *
     * Un `exerciseId` à null (définition supprimée, FK SET NULL) est **conservé
     * en ligne** : le volume a bien eu lieu. C'est l'appelant qui décide s'il
     * peut lui attribuer un groupe musculaire — sans définition, il n'a plus de
     * zones, donc il ne colore rien.
     *
     * Périmètre : celui de `workingSetWindow()`, comme les deux méthodes
     * ci-dessus — échauffement exclu, exercice sauté exclu, série non chiffrée
     * exclue (cf. `measured()`), statut de la séance non filtré.
     *
     * @return list<array{scheduledId: int, exerciseId: int|null, workingSets: int}>
     */
    public function gymTotalsByScheduledAndExerciseForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $qb = $this->workingSetWindow($owner, $start, $end)
            ->select(
                's.id AS scheduledId',
                'IDENTITY(le.exercise) AS exerciseId',
                'COUNT(ls.id) AS workingSets',
            )
            ->groupBy('s.id')
            ->addGroupBy('exerciseId')
            ->orderBy('s.id', 'ASC');

        return array_values(array_map(static fn (array $row): array => [
            'scheduledId' => (int) $row['scheduledId'],
            'exerciseId' => null !== $row['exerciseId'] ? (int) $row['exerciseId'] : null,
            'workingSets' => (int) $row['workingSets'],
        ], $qb->getQuery()->getArrayResult()));
    }

    /**
     * Chaque exercice à chacune de ses séances, sur une fenêtre : la matière du
     * KondenC (#142), qui en tire l'exercice le plus fait, sa pile de disques par
     * séance, le plus gros progrès et les traits de profil.
     *
     * Une ligne par (séance, exercice), aucune entité hydratée. `heavySets` compte
     * les séries chargées à `$heavyReps` répétitions ou moins, `loadedSets` toutes
     * les séries chargées ; `e1rm` a la définition des courbes de progression.
     *
     * Un exercice supprimé (FK en SET NULL) garde sa ligne, sous un `exerciseId`
     * null : son volume compte, il ne peut juste plus être nommé.
     *
     * Périmètre : celui de `workingSetWindow()`.
     *
     * @return list<array{scheduledId: int, date: \DateTimeImmutable, exerciseId: int|null, workingSets: int, reps: int, tonnageKg: float, loadedSets: int, heavySets: int, e1rm: float}> de la plus ancienne à la plus récente
     */
    public function exerciseSessionsForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end, int $heavyReps): array
    {
        $rows = $this->workingSetWindow($owner, $start, $end)
            ->select(
                's.id AS scheduledId',
                's.scheduledDate AS date',
                'IDENTITY(le.exercise) AS exerciseId',
                'COUNT(ls.id) AS workingSets',
                'SUM(COALESCE(ls.reps, 0)) AS reps',
                'SUM(CASE WHEN ls.reps IS NOT NULL AND ls.weightKg IS NOT NULL THEN ls.reps * ls.weightKg ELSE 0 END) AS tonnage',
                'SUM(CASE WHEN ls.weightKg > 0 AND ls.reps > 0 THEN 1 ELSE 0 END) AS loadedSets',
                'SUM(CASE WHEN ls.weightKg > 0 AND ls.reps > 0 AND ls.reps <= :heavyReps THEN 1 ELSE 0 END) AS heavySets',
                self::bestE1rm('ls').' AS e1rm',
            )
            ->setParameter('heavyReps', $heavyReps)
            ->groupBy('s.id')
            ->addGroupBy('s.scheduledDate')
            ->addGroupBy('exerciseId')
            ->orderBy('s.scheduledDate', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(static function (array $row): array {
            $date = $row['date'];

            return [
                'scheduledId' => (int) $row['scheduledId'],
                'date' => $date instanceof \DateTimeImmutable ? $date : new \DateTimeImmutable((string) $date),
                'exerciseId' => null !== $row['exerciseId'] ? (int) $row['exerciseId'] : null,
                'workingSets' => (int) $row['workingSets'],
                'reps' => (int) $row['reps'],
                'tonnageKg' => (float) $row['tonnage'],
                'loadedSets' => (int) $row['loadedSets'],
                'heavySets' => (int) $row['heavySets'],
                'e1rm' => (float) $row['e1rm'],
            ];
        }, $rows));
    }

    /**
     * La charge maximale soulevée sur chaque exercice **avant** une date : la
     * référence contre laquelle se juge un record de la fenêtre.
     *
     * Un record est un fait relatif à un passé. Sans borne haute il n'y a pas
     * de passé à comparer, et la méthode n'a rien à dire : l'appelant ne
     * l'appelle donc que sur une fenêtre bornée (« depuis le début » n'a pas de
     * *nouveaux* records, il n'a que des records).
     *
     * @return array<int, float> charge max, indexée par identifiant d'exercice
     */
    public function maxWeightByExerciseBefore(User $owner, \DateTimeImmutable $before): array
    {
        $rows = $this->workingSetWindow($owner, null, null)
            ->select('IDENTITY(le.exercise) AS exerciseId', 'MAX(ls.weightKg) AS topWeight')
            ->andWhere('le.exercise IS NOT NULL')
            ->andWhere('ls.weightKg IS NOT NULL')
            ->andWhere('s.scheduledDate < :before')
            ->setParameter('before', $before, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->groupBy('exerciseId')
            ->getQuery()
            ->getArrayResult();

        $max = [];
        foreach ($rows as $row) {
            $max[(int) $row['exerciseId']] = (float) $row['topWeight'];
        }

        return $max;
    }

    /**
     * La matière des records battus d'une page du flux d'amis (#126) : pour
     * chaque séance de chaque auteur, et chaque exercice demandé, les charges
     * soulevées avec le plus de répétitions faites à chacune.
     *
     * Une ligne par (séance, exercice, charge), pas par série : c'est ce qui
     * suffit à rejouer la règle du record (la charge, puis les répétitions à
     * charge égale ; au poids du corps, les répétitions seules) sans remonter
     * chaque série de l'historique. `weightKg` null et 0 restent deux lignes,
     * l'appelant les lit pareil (`unloaded()`).
     *
     * Même périmètre que `workingSetScope()` au mot près (échauffement, exercice
     * sauté et série non chiffrée exclus, statut non filtré), mais sur plusieurs
     * propriétaires : le flux mêle les séances de ses amis et les siennes.
     * Bornée en haut par `$until` : rien après la séance la plus récente de la
     * page ne peut servir de référence.
     *
     * @param list<int> $ownerIds
     * @param list<int> $exerciseIds
     *
     * @return list<array{ownerId: int, exerciseId: int, scheduledWorkoutId: int, date: \DateTimeImmutable, weightKg: float|null, reps: int}>
     */
    public function loadsBySessionForOwners(array $ownerIds, array $exerciseIds, \DateTimeImmutable $until): array
    {
        if ([] === $ownerIds || [] === $exerciseIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('ls')
            ->select(
                'IDENTITY(s.owner) AS ownerId',
                'IDENTITY(le.exercise) AS exerciseId',
                's.id AS scheduledWorkoutId',
                's.scheduledDate AS date',
                'ls.weightKg AS weightKg',
                'MAX(COALESCE(ls.reps, 0)) AS reps',
            )
            ->join('ls.loggedExercise', 'le')
            ->join('le.scheduledWorkout', 's')
            ->andWhere('s.owner IN (:owners)')
            ->andWhere('le.exercise IN (:exercises)')
            ->andWhere('le.skipped = false')
            ->andWhere('ls.setType != :warmup')
            ->andWhere(self::measured('ls'))
            ->andWhere('s.scheduledDate <= :until')
            ->setParameter('owners', $ownerIds)
            ->setParameter('exercises', $exerciseIds)
            ->setParameter('warmup', SetType::WARMUP->value)
            ->setParameter('until', $until, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->groupBy('s.owner')
            ->addGroupBy('le.exercise')
            ->addGroupBy('s.id')
            ->addGroupBy('s.scheduledDate')
            ->addGroupBy('ls.weightKg')
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(static function (array $row): array {
            $date = $row['date'];

            return [
                'ownerId' => (int) $row['ownerId'],
                'exerciseId' => (int) $row['exerciseId'],
                'scheduledWorkoutId' => (int) $row['scheduledWorkoutId'],
                'date' => $date instanceof \DateTimeImmutable ? $date : new \DateTimeImmutable((string) $date),
                'weightKg' => null !== $row['weightKg'] ? (float) $row['weightKg'] : null,
                'reps' => (int) $row['reps'],
            ];
        }, $rows));
    }

    /**
     * Le périmètre des agrégats : « les séries de travail de cet utilisateur »,
     * éventuellement bornées dans le temps. Mêmes filtres que
     * `workingSetScope()` au mot près — échauffement, exercice sauté et série
     * non chiffrée exclus — mais sans restriction d'exercice : ici on lit tout
     * ce qui a été fait.
     *
     * Les bornes sont facultatives et indépendantes, comme partout dans les
     * statistiques : « depuis le début » n'a pas de borne basse.
     */
    private function workingSetWindow(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('ls')
            ->join('ls.loggedExercise', 'le')
            ->join('le.scheduledWorkout', 's')
            ->andWhere('s.owner = :owner')
            ->andWhere('le.skipped = false')
            ->andWhere('ls.setType != :warmup')
            ->andWhere(self::measured('ls'))
            ->setParameter('owner', $owner)
            ->setParameter('warmup', SetType::WARMUP->value);

        if (null !== $start) {
            $qb->andWhere('s.scheduledDate >= :windowStart')
                ->setParameter('windowStart', $start, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }

        if (null !== $end) {
            $qb->andWhere('s.scheduledDate <= :windowEnd')
                ->setParameter('windowEnd', $end, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }

        return $qb;
    }

    /**
     * Socle commun des lectures de performance : les séries de travail d'un
     * utilisateur sur un jeu d'exercices, en projection scalaire (aucune entité
     * hydratée).
     *
     * Le statut de la séance n'est PAS filtré : le réalisé est un fait dès
     * qu'il est écrit, une séance encore PLANNED en cours de synchro compte
     * déjà. Un exercice sauté, lui, est écarté même s'il porte des séries
     * abandonnées — même règle que LogMetrics. Une série cochée sans aucune
     * valeur est écartée aussi (cf. `measured()`) : elle n'a rien à dire d'une
     * performance.
     *
     * @param list<int> $exerciseIds
     */
    private function workingSetRows(User $owner, array $exerciseIds): \Doctrine\ORM\QueryBuilder
    {
        return $this->workingSetScope($owner, $exerciseIds)
            ->select(
                'IDENTITY(le.exercise) AS exerciseId',
                's.id AS scheduledWorkoutId',
                's.scheduledDate AS date',
                'ls.setType AS setType',
                'ls.reps AS reps',
                'ls.weightKg AS weightKg',
                'ls.durationSeconds AS durationSeconds',
                'ls.rpe AS rpe',
            )
            ->orderBy('exerciseId', 'ASC')
            ->addOrderBy('s.scheduledDate', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->addOrderBy('le.position', 'ASC')
            ->addOrderBy('ls.position', 'ASC');
    }

    /**
     * Le périmètre, sans projection ni tri : « les séries de travail de cet
     * utilisateur sur ces exercices ». C'est la définition que les trois
     * lectures partagent — dernière performance, record, séances récentes — et
     * la seule chose qui garantit qu'elles parlent du même réalisé.
     *
     * @param list<int> $exerciseIds
     */
    private function workingSetScope(User $owner, array $exerciseIds): \Doctrine\ORM\QueryBuilder
    {
        return $this->createQueryBuilder('ls')
            ->join('ls.loggedExercise', 'le')
            ->join('le.scheduledWorkout', 's')
            ->andWhere('s.owner = :owner')
            ->andWhere('le.exercise IN (:exercises)')
            ->andWhere('le.skipped = false')
            ->andWhere('ls.setType != :warmup')
            ->andWhere(self::measured('ls'))
            ->setParameter('owner', $owner)
            ->setParameter('exercises', $exerciseIds)
            ->setParameter('warmup', SetType::WARMUP->value);
    }

    /**
     * Le FROM/WHERE des sous-requêtes corrélées, identique à toutes : mêmes
     * filtres que la requête externe, mais restreints à l'exercice de la ligne
     * courante. Écrit une seule fois pour que les bornes (dernière séance,
     * record de charge, de répétitions ou de temps) ne puissent pas diverger de
     * leur périmètre.
     *
     * `$extra` ajoute la restriction propre à une lecture, et elle n'est pas
     * facultative quand la requête externe en porte une : sans elle, le MAX
     * serait cherché sur des lignes que le filtre externe écarte, et la
     * comparaison ne trouverait rien. Le cas concret est le maximum de
     * répétitions au poids du corps — un `MAX(reps)` pris sur les séries
     * lestées ne correspond à aucune série à vide, et le record disparaîtrait.
     */
    private function correlatedFrom(?string $extra = null): string
    {
        return 'FROM '.LoggedSet::class.' ls2'
            .' JOIN ls2.loggedExercise le2'
            .' JOIN le2.scheduledWorkout s2'
            .' WHERE le2.exercise = le.exercise'
            .' AND s2.owner = :owner'
            .' AND le2.skipped = false'
            .' AND ls2.setType != :warmup'
            .' AND '.self::measured('ls2')
            .(null === $extra ? '' : ' AND '.$extra);
    }

    /**
     * « La série ne porte aucune charge ajoutée » : c'est ce qui définit le
     * poids du corps ici. `NULL` est la forme normale (rien de saisi), `0` la
     * forme importée — les deux disent la même chose et doivent se lire
     * pareil, sinon un historique repris ferait sauter le record.
     */
    private static function unloaded(string $alias): string
    {
        return sprintf('(%1$s.weightKg IS NULL OR %1$s.weightKg = 0)', $alias);
    }

    /**
     * Le meilleur 1RM estimé d'un groupe de séries (Epley), 0 quand aucune ne
     * s'y prête. Écrit une fois : une courbe et un progrès annoncé ne doivent pas
     * estimer différemment.
     */
    private static function bestE1rm(string $alias): string
    {
        return sprintf(
            'MAX(CASE WHEN %1$s.weightKg > 0 AND %1$s.reps = 1 THEN %1$s.weightKg'
            .' WHEN %1$s.weightKg > 0 AND %1$s.reps > 1 AND %1$s.reps <= %2$d THEN %1$s.weightKg * (30 + %1$s.reps) / 30'
            .' ELSE 0 END)',
            $alias,
            self::E1RM_MAX_REPS,
        );
    }

    /**
     * Le pendant SQL de `LoggedSet::countsAsWorking()` : une série n'entre dans
     * le volume que si elle est CHIFFRÉE — au moins une répétition, ou au moins
     * une seconde. Une série cochée sans valeur (« ? » à l'écran) a bien eu
     * lieu, mais elle ne mesure rien : la compter gonflerait le décompte de
     * séries, la ventilation par région et la moyenne par séance avec du vide,
     * et ferait remonter une séance sans contenu comme « dernière performance ».
     *
     * `COALESCE` plutôt que `reps > 0` seul : en SQL `NULL > 0` ne vaut pas
     * faux, il vaut NULL — et une série en durée, qui n'a pas de répétitions,
     * doit rester dans le périmètre.
     *
     * Le prédicat est paramétré par l'alias parce qu'il sert aussi dans les
     * sous-requêtes corrélées (`ls2`), dont le périmètre doit être identique à
     * celui de la requête externe au mot près.
     *
     * Les deux définitions, PHP et SQL, doivent bouger ensemble.
     */
    private static function measured(string $alias): string
    {
        return sprintf('(COALESCE(%1$s.reps, 0) > 0 OR COALESCE(%1$s.durationSeconds, 0) > 0)', $alias);
    }

    /**
     * Normalise les lignes scalaires : selon la version de Doctrine, un champ
     * `enumType` et une colonne date reviennent déjà convertis ou sous leur
     * forme brute. On ne laisse pas ce doute remonter jusqu'au service.
     *
     * @param array<array<string, mixed>> $rows
     *
     * @return list<PerfRow>
     */
    private function hydrateRows(array $rows): array
    {
        return array_values(array_map(static function (array $row): array {
            $date = $row['date'];
            $type = $row['setType'];

            return [
                'exerciseId' => (int) $row['exerciseId'],
                'scheduledWorkoutId' => (int) $row['scheduledWorkoutId'],
                'date' => $date instanceof \DateTimeImmutable
                    ? $date
                    : new \DateTimeImmutable((string) $date),
                'setType' => $type instanceof SetType ? $type : SetType::from((string) $type),
                'reps' => null !== $row['reps'] ? (int) $row['reps'] : null,
                'weightKg' => null !== $row['weightKg'] ? (float) $row['weightKg'] : null,
                'durationSeconds' => null !== $row['durationSeconds'] ? (int) $row['durationSeconds'] : null,
                'rpe' => null !== $row['rpe'] ? (int) $row['rpe'] : null,
            ];
        }, $rows));
    }
}
