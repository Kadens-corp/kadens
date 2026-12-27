<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Exercise;
use App\Entity\User;
use App\Enum\SetType;
use App\Repository\LoggedSetRepository;

/**
 * « La dernière fois, j'avais fait quoi ? » et « c'est quoi mon record ? » — les
 * deux questions qu'on se pose entre deux séries, et la raison d'être de l'app
 * en séance (KL-04).
 *
 * Le service ne lit QUE le réalisé (LoggedSet), jamais le prescrit : un record
 * est un fait, pas une intention. Et il ne lit que le réalisé de l'utilisateur
 * demandé — un exercice de la bibliothèque globale est pratiqué par tout le
 * monde, son historique n'appartient qu'à celui qui l'a fait.
 *
 * Deux règles portées par les requêtes elles-mêmes (LoggedSetRepository) :
 * l'échauffement n'entre jamais dans un record ni dans une dernière
 * performance, et un exercice sauté n'apporte rien même s'il porte des séries
 * abandonnées. Même périmètre que LogMetrics, à dessein.
 *
 * @phpstan-import-type PerfRow from LoggedSetRepository
 *
 * @phpstan-type PerfSetGroup array{type: SetType, typeLabel: string|null, count: int, detail: string, effort: string, weightKg: float|null, reps: int|null, durationSeconds: int|null, firstIndex: int, lastIndex: int}
 * @phpstan-type LastPerformance array{scheduledWorkoutId: int, date: \DateTimeImmutable, sets: list<PerfSetGroup>, workingSets: int, tonnageKg: float, topWeightKg: float|null}
 * @phpstan-type BestSet array{scheduledWorkoutId: int, date: \DateTimeImmutable, weightKg: float, reps: int|null, durationSeconds: int|null, type: SetType, detail: string}
 * @phpstan-type BestHold array{scheduledWorkoutId: int, date: \DateTimeImmutable, durationSeconds: int, reps: int|null, type: SetType, detail: string}
 * @phpstan-type BestRepMax array{scheduledWorkoutId: int, date: \DateTimeImmutable, reps: int, type: SetType, detail: string}
 * @phpstan-type ExerciseHistory array{last: LastPerformance|null, best: BestSet|null, bestReps: BestRepMax|null}
 */
final class PerformanceHistory
{
    public function __construct(
        private readonly LoggedSetRepository $sets,
        private readonly UnitFormatter $units,
    ) {
    }

    /**
     * La dernière fois que cet exercice a été fait : sa date, la séance datée
     * d'où il vient, et ses séries de travail condensées à la manière de
     * `detailedSetGroups` (les séries consécutives identiques fusionnent, le
     * rang réel est conservé).
     *
     * null quand l'exercice n'a jamais été fait : un exercice sans historique
     * n'affiche rien, pas un cadre vide.
     *
     * @return LastPerformance|null
     */
    public function lastPerformance(User $user, Exercise $exercise): ?array
    {
        $id = $exercise->getId();
        if (null === $id) {
            return null;
        }

        return $this->lastByExercise($user, [$id])[$id] ?? null;
    }

    /**
     * Les `limit` dernières séances où cet exercice a été fait, la plus récente
     * d'abord, chacune sous **la même forme** qu'une dernière performance : ce
     * sont les mêmes séries lues par la même règle, et `recentSessions()[0]` est
     * exactement ce que `lastPerformance()` rend.
     *
     * C'est la trajectoire que KL-17 sert au téléphone, là où le bootstrap ne
     * descend que le dernier point. Le tableau est **vide** quand l'exercice n'a
     * jamais été fait, jamais une liste d'entrées creuses.
     *
     * @return list<LastPerformance>
     */
    public function recentSessions(User $user, Exercise $exercise, int $limit): array
    {
        $id = $exercise->getId();
        if (null === $id) {
            return [];
        }

        // Regroupement par séance en préservant l'ordre d'arrivée : le tri
        // (date décroissante, puis identifiant) est déjà celui de la requête,
        // et c'est lui qui départage deux séances du même jour.
        $bySession = [];
        foreach ($this->sets->findRecentWorkingSetsForExercise($user, $id, $limit) as $row) {
            $bySession[$row['scheduledWorkoutId']][] = $row;
        }

        return array_values(array_map($this->summarize(...), $bySession));
    }

    /**
     * Le record de charge : la série de travail la plus lourde jamais faite sur
     * cet exercice. null quand il n'a jamais été chargé (poids du corps, série
     * en durée) — il n'y a pas de record de **charge** sans kilos. Le poids du
     * corps a le sien, en répétitions : `bestRepMax()`.
     *
     * @return BestSet|null
     */
    public function bestSet(User $user, Exercise $exercise): ?array
    {
        $id = $exercise->getId();
        if (null === $id) {
            return null;
        }

        return $this->bestByExercise($user, [$id])[$id] ?? null;
    }

    /**
     * Le record au poids du corps : la plus longue série de travail jamais
     * enchaînée **sans charge** sur cet exercice. `bestRepMaxesForIds()` pour un
     * seul exercice, ce que `PerformanceHistoryPayload::build()` sert à la fiche.
     *
     * @return BestRepMax|null
     */
    public function bestRepMax(User $user, Exercise $exercise): ?array
    {
        $id = $exercise->getId();
        if (null === $id) {
            return null;
        }

        return $this->bestRepMaxesForIds($user, [$id])[$id] ?? null;
    }

    /**
     * Les records de charge d'un jeu d'exercices, indexés par identifiant —
     * `bestSet()` en une requête pour plusieurs exercices, sans la dernière
     * performance que `bulkForIds()` ramène avec.
     *
     * C'est ce dont la fiche athlète a besoin (`AthleteRecords`) : elle ne lit
     * qu'un record par case, la trajectoire ne la regarde pas. Les exercices
     * jamais chargés sont **absents**, comme partout ici.
     *
     * @param list<int> $ids
     *
     * @return array<int, BestSet>
     */
    public function bestSetsForIds(User $user, array $ids): array
    {
        return $this->bestByExercise($user, $ids);
    }

    /**
     * Le pendant en temps : la série de travail la plus **longue** jamais tenue
     * sur chaque exercice demandé. Un gainage ou une suspension n'a pas de
     * charge — `bestSetsForIds()` les laisse vides à jamais, et c'est correct :
     * il n'y a pas de record sans kilos, mais il y a un record sans charge.
     *
     * Départage : à durée égale, la plus récente. Les lignes arrivent déjà
     * triées séance la plus récente d'abord, la première rencontrée est donc la
     * bonne — même appui que `lastByExercise()`.
     *
     * @param list<int> $ids
     *
     * @return array<int, BestHold>
     */
    public function bestHoldsForIds(User $user, array $ids): array
    {
        $best = [];

        foreach ($this->sets->findLongestWorkingSetsForExercises($user, $ids) as $row) {
            $exerciseId = $row['exerciseId'];
            if (isset($best[$exerciseId])) {
                continue;
            }

            $best[$exerciseId] = [
                'scheduledWorkoutId' => $row['scheduledWorkoutId'],
                'date' => $row['date'],
                // Garanti non nul par la requête (durationSeconds IS NOT NULL).
                'durationSeconds' => (int) $row['durationSeconds'],
                'reps' => $row['reps'],
                'type' => $row['setType'],
                'detail' => $this->detail($row),
            ];
        }

        return $best;
    }

    /**
     * Le pendant en répétitions : la plus longue série jamais enchaînée **au
     * poids du corps** sur chaque exercice demandé. C'est le record d'une
     * traction, d'une pompe ou d'un dips — mouvements dont la charge, quand
     * elle existe, répond à une autre question (`bestSetsForIds()`).
     *
     * Départage : à nombre de répétitions égal, la plus récente. Les lignes
     * arrivent déjà triées séance la plus récente d'abord, la première
     * rencontrée est donc la bonne — même appui que `bestHoldsForIds()`.
     *
     * @param list<int> $ids
     *
     * @return array<int, BestRepMax>
     */
    public function bestRepMaxesForIds(User $user, array $ids): array
    {
        $best = [];

        foreach ($this->sets->findMostRepsUnloadedWorkingSetsForExercises($user, $ids) as $row) {
            $exerciseId = $row['exerciseId'];
            if (isset($best[$exerciseId])) {
                continue;
            }

            $best[$exerciseId] = [
                'scheduledWorkoutId' => $row['scheduledWorkoutId'],
                'date' => $row['date'],
                // Garanti non nul par la requête (reps IS NOT NULL).
                'reps' => (int) $row['reps'],
                'type' => $row['setType'],
                'detail' => $this->detail($row),
            ];
        }

        return $best;
    }

    /**
     * Dernière performance et records pour tout un jeu d'exercices, indexés par
     * identifiant d'exercice. **Trois requêtes, quel que soit le nombre
     * d'exercices** : le bootstrap mobile (KL-14) l'appelle sur la bibliothèque
     * entière, un N+1 le rendrait inutilisable.
     *
     * Deux records, parce que deux questions : `best` est la charge la plus
     * lourde, `bestReps` le plus de répétitions **au poids du corps**. C'est ce
     * second-là qui fait qu'une pompe, une traction ou un dips peut être battu
     * en séance — sans lui, le téléphone n'a rien à comparer et la couronne ne
     * s'allume jamais sur un mouvement qu'on ne charge pas. Même lecture que la
     * case « Pompes » de la fiche athlète (`AthleteRecords`, `RecordMetric::REPS`).
     *
     * Les exercices sans aucun historique sont **absents** du tableau : rien à
     * dire n'est pas la même chose qu'un zéro, et le transporter jusqu'au
     * téléphone n'apporterait que du volume.
     *
     * @param iterable<Exercise> $exercises
     *
     * @return array<int, ExerciseHistory>
     */
    public function bulkFor(User $user, iterable $exercises): array
    {
        $ids = [];
        foreach ($exercises as $exercise) {
            $id = $exercise->getId();
            if (null !== $id) {
                $ids[$id] = $id;
            }
        }

        return $this->bulkForIds($user, array_values($ids));
    }

    /**
     * Même chose depuis des identifiants nus. Le bootstrap mobile (KL-14) passe
     * par là : il rend l'historique de la bibliothèque **entière** même quand la
     * réponse ne transporte qu'un delta d'exercices, et hydrater des centaines
     * d'entités pour ne lire que leur `id` serait le seul coût de l'opération.
     *
     * @param list<int> $ids
     *
     * @return array<int, ExerciseHistory>
     */
    public function bulkForIds(User $user, array $ids): array
    {
        $last = $this->lastByExercise($user, $ids);
        $best = $this->bestByExercise($user, $ids);
        $bestReps = $this->bestRepMaxesForIds($user, $ids);

        $history = [];
        foreach ($ids as $id) {
            if (!isset($last[$id]) && !isset($best[$id])) {
                continue;
            }

            $history[$id] = [
                'last' => $last[$id] ?? null,
                'best' => $best[$id] ?? null,
                'bestReps' => $bestReps[$id] ?? null,
            ];
        }

        return $history;
    }

    /**
     * La dernière performance seule, sans les records : une requête au lieu de
     * trois. Pour qui prépare une séance et n'a pas de record à battre.
     *
     * @param list<int> $ids
     *
     * @return array<int, LastPerformance>
     */
    public function lastForIds(User $user, array $ids): array
    {
        return $this->lastByExercise($user, $ids);
    }

    /**
     * Une requête, puis regroupement en mémoire par exercice.
     *
     * Les lignes arrivent déjà triées séance la plus récente d'abord : on garde
     * la première séance rencontrée pour chaque exercice et on ignore les
     * suivantes. C'est ce qui départage deux séances portées par la MÊME date
     * (matin et soir) — la sous-requête ne borne que la date.
     *
     * @param list<int> $ids
     *
     * @return array<int, LastPerformance>
     */
    private function lastByExercise(User $user, array $ids): array
    {
        $byExercise = [];

        foreach ($this->sets->findLastWorkingSetsForExercises($user, $ids) as $row) {
            $exerciseId = $row['exerciseId'];

            if (!isset($byExercise[$exerciseId])) {
                $byExercise[$exerciseId] = ['session' => $row['scheduledWorkoutId'], 'rows' => [$row]];
                continue;
            }

            if ($byExercise[$exerciseId]['session'] !== $row['scheduledWorkoutId']) {
                continue;
            }

            $byExercise[$exerciseId]['rows'][] = $row;
        }

        $performances = [];
        foreach ($byExercise as $exerciseId => $performance) {
            $performances[$exerciseId] = $this->summarize($performance['rows']);
        }

        return $performances;
    }

    /**
     * Les séries de travail d'**une** séance, résumées : leur condensé, leur
     * nombre, le tonnage et la charge maximale. Écrit une seule fois pour la
     * dernière performance et pour chaque point de la trajectoire (KL-17) —
     * deux calculs du même résumé finiraient par ne plus donner le même chiffre.
     *
     * @param non-empty-list<PerfRow> $rows
     *
     * @return LastPerformance
     */
    private function summarize(array $rows): array
    {
        return [
            'scheduledWorkoutId' => $rows[0]['scheduledWorkoutId'],
            'date' => $rows[0]['date'],
            'sets' => $this->condense($rows),
            'workingSets' => \count($rows),
            'tonnageKg' => $this->tonnage($rows),
            'topWeightKg' => $this->topWeight($rows),
        ];
    }

    /**
     * Une requête, puis choix de la meilleure ligne par exercice.
     *
     * La requête a déjà ramené les seules séries portant la charge maximale :
     * il reste à départager les ex æquo, et une charge égale se départage aux
     * répétitions (5 × 100 kg vaut mieux que 3 × 100 kg), puis à la date la
     * plus récente. Un record battu de justesse reste le record le plus récent.
     *
     * @param list<int> $ids
     *
     * @return array<int, BestSet>
     */
    private function bestByExercise(User $user, array $ids): array
    {
        $best = [];

        foreach ($this->sets->findBestWorkingSetsForExercises($user, $ids) as $row) {
            $exerciseId = $row['exerciseId'];
            $current = $best[$exerciseId] ?? null;

            if (null !== $current && !$this->beats($row, $current)) {
                continue;
            }

            $best[$exerciseId] = $row;
        }

        return array_map(fn (array $row): array => [
            'scheduledWorkoutId' => $row['scheduledWorkoutId'],
            'date' => $row['date'],
            // Garanti non nul par la requête (weightKg IS NOT NULL) ; l'affirmer
            // ici évite de rendre le type de retour ambigu pour l'appelant.
            'weightKg' => (float) $row['weightKg'],
            'reps' => $row['reps'],
            'durationSeconds' => $row['durationSeconds'],
            'type' => $row['setType'],
            'detail' => $this->detail($row),
        ], $best);
    }

    /**
     * @param PerfRow $candidate
     * @param PerfRow $current
     */
    private function beats(array $candidate, array $current): bool
    {
        if (($candidate['reps'] ?? 0) !== ($current['reps'] ?? 0)) {
            return ($candidate['reps'] ?? 0) > ($current['reps'] ?? 0);
        }

        return $candidate['date'] > $current['date'];
    }

    /**
     * Condense les séries consécutives identiques (même type et mêmes valeurs),
     * en conservant leur rang réel — `firstIndex`/`lastIndex` permettent
     * d'afficher « 02 — 04 » sans perdre la numérotation, exactement comme
     * `PlanFlattener::detailedSetGroups` côté prescrit.
     *
     * Les rangs sont ceux des séries **de travail** : l'échauffement n'est
     * jamais remonté, il ne peut donc pas décaler la numérotation d'une lecture
     * à l'autre.
     *
     * @param list<PerfRow> $rows
     *
     * @return list<PerfSetGroup>
     */
    private function condense(array $rows): array
    {
        $groups = [];
        $position = 0;

        foreach ($rows as $row) {
            ++$position;
            $effort = $this->effort($row);
            $detail = $this->detail($row);
            $key = $row['setType']->value.'|'.$detail;

            $lastIndex = array_key_last($groups);
            if (null !== $lastIndex && $groups[$lastIndex]['key'] === $key) {
                ++$groups[$lastIndex]['count'];
                $groups[$lastIndex]['lastIndex'] = $position;
                continue;
            }

            $short = $row['setType']->shortLabel();
            $groups[] = [
                'key' => $key,
                'type' => $row['setType'],
                'typeLabel' => '' !== $short ? $short : null,
                'count' => 1,
                'detail' => $detail,
                'effort' => $effort,
                'weightKg' => $row['weightKg'],
                'reps' => $row['reps'],
                'durationSeconds' => $row['durationSeconds'],
                'firstIndex' => $position,
                'lastIndex' => $position,
            ];
        }

        // On retire la clé technique de regroupement.
        return array_map(
            static fn (array $g): array => [
                'type' => $g['type'],
                'typeLabel' => $g['typeLabel'],
                'count' => $g['count'],
                'detail' => $g['detail'],
                'effort' => $g['effort'],
                'weightKg' => $g['weightKg'],
                'reps' => $g['reps'],
                'durationSeconds' => $g['durationSeconds'],
                'firstIndex' => $g['firstIndex'],
                'lastIndex' => $g['lastIndex'],
            ],
            $groups,
        );
    }

    /**
     * L'effort d'une série sans sa charge. Le réalisé n'a pas de
     * `PrescriptionType` pour trancher entre reps et durée — il porte ses
     * valeurs, on lit celle qui est renseignée. Une série en durée pure
     * (gainage) n'a pas de répétitions.
     *
     * @param PerfRow $row
     */
    private function effort(array $row): string
    {
        if (null === $row['reps'] && null !== $row['durationSeconds']) {
            return $this->units->duration($row['durationSeconds']);
        }

        return sprintf('%s reps', $row['reps'] ?? '?');
    }

    /**
     * @param PerfRow $row
     */
    private function detail(array $row): string
    {
        $detail = $this->effort($row);

        if (null !== $row['weightKg']) {
            $detail .= ' @ '.$this->units->weight($row['weightKg']);
        }

        return $detail;
    }

    /**
     * @param list<PerfRow> $rows
     */
    private function tonnage(array $rows): float
    {
        $tonnage = 0.0;
        foreach ($rows as $row) {
            if (null !== $row['reps'] && null !== $row['weightKg']) {
                $tonnage += $row['reps'] * $row['weightKg'];
            }
        }

        return $tonnage;
    }

    /**
     * @param list<PerfRow> $rows
     */
    private function topWeight(array $rows): ?float
    {
        $top = null;
        foreach ($rows as $row) {
            $weight = $row['weightKg'];
            if (null !== $weight && (null === $top || $weight > $top)) {
                $top = $weight;
            }
        }

        return $top;
    }
}
