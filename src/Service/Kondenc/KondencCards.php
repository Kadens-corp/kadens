<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use App\Enum\BadgeFamily;
use App\Enum\KondencCard;
use App\Service\BodyLoad;

/**
 * Les cartes du KondenC (#142) : ce que chacune raconte, et quand elle se tait.
 *
 * **Une carte sans rien à dire n'existe pas** : jamais de « 0 kg soulevé » pour
 * un coureur. Chaque méthode rend donc ses données, ou null.
 *
 * Service pur : des faits en entrée, des tableaux en sortie. Aucun texte ni
 * dessin ici, c'est l'affaire du gabarit.
 *
 * @phpstan-import-type ExerciseSession from KondencFacts
 *
 * @phpstan-type Card array{card: KondencCard, data: array<string, mixed>}
 */
final readonly class KondencCards
{
    /** Une moyenne de forme sur trois séances ne raconte pas une année. */
    private const int MIN_RATED_SESSIONS = 10;

    /** Sauté une fois, c'est un jour sans ; ce n'est pas encore une habitude. */
    private const int MIN_SKIPS = 2;

    private const int MIN_PROGRESS_SESSIONS = 4;

    /** Un mois creux ne se voit qu'à côté d'autres mois. */
    private const int MIN_FULL_MONTHS = 3;

    private const int PLATE_KG = 20;

    /** Au-delà, les dessins ne se lisent plus sur un téléphone. */
    private const int MAX_BADGES = 9;

    /** En dessous, la carte dirait « 3 km » à quelqu'un qui ne court pas. */
    private const int MIN_ENDURANCE_METERS = 10000;

    public function __construct(
        private KondencEquivalences $equivalences,
        private KondencProfiler $profiler,
        private BodyLoad $bodyLoad,
    ) {
    }

    /** @return list<Card> vide sans aucune séance faite dans l'année */
    public function for(KondencFacts $facts): array
    {
        if ([] === $facts->sessions) {
            return [];
        }

        $cards = [];
        foreach (KondencCard::cases() as $card) {
            $data = match ($card) {
                KondencCard::OPENING => ['year' => $facts->edition->year, 'beta' => $facts->edition->beta, 'firstSession' => $facts->sessions[0]['date']],
                KondencCard::SESSIONS => $this->sessions($facts),
                KondencCard::HOURS => $this->hours($facts),
                KondencCard::REGULARITY => $this->regularity($facts),
                KondencCard::TONNAGE => $this->tonnage($facts),
                KondencCard::ENDURANCE => $this->endurance($facts),
                KondencCard::BODY => $this->body($facts),
                KondencCard::EXERCISE => $this->exercise($facts),
                KondencCard::FEATS => $this->feats($facts),
                KondencCard::RECORD_SESSIONS => $this->recordSessions($facts),
                KondencCard::FEELING => $this->feeling($facts),
                KondencCard::PLANNED => $this->planned($facts),
                KondencCard::DARK_SIDE => $this->darkSide($facts),
                KondencCard::BADGES => $this->badges($facts),
                KondencCard::PROFILE => $this->profile($facts),
                KondencCard::RECAP => $this->recap($facts),
            };

            if (null !== $data) {
                $cards[] = ['card' => $card, 'data' => $data];
            }
        }

        return $cards;
    }

    /** @return array<string, mixed> */
    private function sessions(KondencFacts $facts): array
    {
        return [
            'sessions' => \count($facts->sessions),
            'activeDays' => $facts->activeDays,
            'unlogged' => $facts->unloggedStrength,
            'days' => array_values(array_unique(array_map(static fn (array $s): string => $s['date']->format('Y-m-d'), $facts->sessions))),
        ];
    }

    /** @return array<string, mixed>|null */
    private function hours(KondencFacts $facts): ?array
    {
        $gym = array_sum($facts->gymSeconds);
        if (0 === $gym && 0 === $facts->watchSeconds) {
            return null;
        }

        return ['gymSeconds' => $gym, 'gymSessions' => \count($facts->gymSeconds), 'watchSeconds' => $facts->watchSeconds];
    }

    /** @return array<string, mixed>|null */
    private function regularity(KondencFacts $facts): ?array
    {
        if ($facts->weeks()['active'] < 2) {
            return null;
        }

        // Lundi d'abord : à égalité, le premier jour de la semaine l'emporte.
        $weekdays = array_fill(1, 7, 0);
        foreach ($facts->sessions as $session) {
            ++$weekdays[(int) $session['date']->format('N')];
        }

        return [
            'bestMonth' => $facts->bestMonth,
            'months' => $facts->sessionsByMonth(),
            'bestStreak' => $facts->bestStreak,
            'favouriteWeekday' => (int) array_search(max($weekdays), $weekdays, true),
        ];
    }

    /** @return array<string, mixed>|null */
    private function tonnage(KondencFacts $facts): ?array
    {
        return $facts->tonnageKg > 0
            ? ['tonnageKg' => $facts->tonnageKg, 'equivalence' => $this->equivalences->weight($facts->tonnageKg)]
            : null;
    }

    /** @return array<string, mixed>|null */
    private function endurance(KondencFacts $facts): ?array
    {
        $meters = array_sum(array_column($facts->sports, 'meters'));
        if ($meters < self::MIN_ENDURANCE_METERS) {
            return null;
        }

        return [
            'meters' => $meters,
            'sports' => $facts->sports,
            'route' => $this->equivalences->route($meters),
            'elevation' => $facts->elevation,
            'summit' => $this->equivalences->summit($facts->elevation),
        ];
    }

    /** @return array<string, mixed>|null */
    private function body(KondencFacts $facts): ?array
    {
        $load = $this->bodyLoad->for($facts->setsByArea);
        if ([] === $load['areas']) {
            return null;
        }

        return [
            'most' => $load['areas'][0],
            'least' => \count($load['areas']) > 1 ? $load['areas'][\count($load['areas']) - 1] : null,
            'levels' => $load['levels'],
        ];
    }

    /**
     * L'exercice fait dans le plus de séances ; à égalité, celui de plus de séries.
     *
     * @return array<string, mixed>|null
     */
    private function exercise(KondencFacts $facts): ?array
    {
        $best = null;
        foreach ($facts->byExercise() as $id => $rows) {
            $sets = array_sum(array_column($rows, 'workingSets'));
            if (null === $best || [\count($rows), $sets] > [\count($best['rows']), $best['sets']]) {
                $best = ['id' => $id, 'rows' => $rows, 'sets' => $sets];
            }
        }

        if (null === $best) {
            return null;
        }

        $tonnage = (float) array_sum(array_column($best['rows'], 'tonnageKg'));

        return [
            'name' => $facts->exerciseNames[$best['id']],
            'sessions' => \count($best['rows']),
            'sets' => $best['sets'],
            'reps' => array_sum(array_column($best['rows'], 'reps')),
            // Au poids du corps, pas de disques : le gabarit montre les reps.
            'tonnageKg' => $tonnage > 0 ? $tonnage : null,
            'plates' => $tonnage > 0
                ? array_map(static fn (array $row): int => (int) round($row['tonnageKg'] / self::PLATE_KG), $best['rows'])
                : [],
            'repsBySession' => array_column($best['rows'], 'reps'),
        ];
    }

    /** @return array<string, mixed>|null */
    private function feats(KondencFacts $facts): ?array
    {
        return [] === $facts->records ? null : [
            'records' => \count($facts->records),
            'dates' => array_map(static fn (array $record): string => $record['date']->format('Y-m-d'), $facts->records),
            'progress' => $this->bestProgress($facts),
        ];
    }

    /**
     * Le plus gros progrès en %, sur le 1RM estimé : le meilleur des deux premières
     * séances contre le meilleur des deux dernières. Deux et pas une, pour qu'un
     * jour sans ne décide pas de l'année.
     *
     * @return array{name: string, percent: int, fromKg: float, toKg: float}|null
     */
    private function bestProgress(KondencFacts $facts): ?array
    {
        $best = null;
        foreach ($facts->byExercise() as $id => $rows) {
            $estimates = array_values(array_filter(array_column($rows, 'e1rm'), static fn (float $kg): bool => $kg > 0));
            $count = \count($estimates);
            if ($count < self::MIN_PROGRESS_SESSIONS) {
                continue;
            }

            $from = max($estimates[0], $estimates[1]);
            $to = max($estimates[$count - 2], $estimates[$count - 1]);
            $percent = (int) round(($to / $from - 1) * 100);
            if ($percent > ($best['percent'] ?? 0)) {
                $best = ['name' => $facts->exerciseNames[$id], 'percent' => $percent, 'fromKg' => round($from, 1), 'toKg' => round($to, 1)];
            }
        }

        return $best;
    }

    /** @return array<string, mixed>|null */
    private function recordSessions(KondencFacts $facts): ?array
    {
        $dates = $facts->dates();
        $peak = static function (array $values) use ($dates): ?array {
            // Le réalisé d'une séance pas encore close n'a pas de date faite.
            $values = array_intersect_key($values, $dates);
            // Une seule séance n'est un record contre rien.
            if (\count($values) < 2) {
                return null;
            }
            $id = (int) array_search(max($values), $values, true);

            return ['date' => $dates[$id], 'value' => $values[$id], 'average' => array_sum($values) / \count($values)];
        };

        $longest = $peak($facts->gymSeconds);
        $heaviest = $peak($facts->tonnageBySession());

        return null === $longest && null === $heaviest ? null : ['longest' => $longest, 'heaviest' => $heaviest];
    }

    /** @return array<string, mixed>|null */
    private function feeling(KondencFacts $facts): ?array
    {
        $rated = array_values(array_filter($facts->sessions, static fn (array $s): bool => null !== $s['feeling']));
        if (\count($rated) < self::MIN_RATED_SESSIONS) {
            return null;
        }

        $levels = array_fill(1, 5, 0);
        $tonnage = $facts->tonnageBySession();
        $best = $rated[0];
        foreach ($rated as $session) {
            ++$levels[$session['feeling']];
            // À forme égale, la plus lourde ; puis la plus récente.
            if ([$session['feeling'], $tonnage[$session['id']] ?? 0.0] >= [$best['feeling'], $tonnage[$best['id']] ?? 0.0]) {
                $best = $session;
            }
        }

        return [
            'average' => round(array_sum(array_column($rated, 'feeling')) / \count($rated), 1),
            'rated' => \count($rated),
            'levels' => $levels,
            'best' => ['date' => $best['date'], 'title' => $best['title']],
        ];
    }

    /** @return array<string, mixed>|null */
    private function planned(KondencFacts $facts): ?array
    {
        $plan = $facts->plan;
        $total = $plan['held'] + $plan['exceeded'] + $plan['lightened'] + $plan['skipped'];

        return 0 === $total ? null : $plan + ['total' => $total, 'percents' => self::percents([
            'held' => $plan['held'],
            'exceeded' => $plan['exceeded'],
            'lightened' => $plan['lightened'],
            'skipped' => $plan['skipped'],
        ])];
    }

    /**
     * Des parts entières qui font 100 : le dessin a cent cases, et des arrondis
     * chacun de son côté en laisseraient une vide ou une de trop. Les cases qui
     * restent vont aux plus grands restes.
     *
     * @param non-empty-array<string, int> $counts dont la somme n'est pas nulle
     *
     * @return array<string, int>
     */
    private static function percents(array $counts): array
    {
        $total = array_sum($counts);
        $percents = array_map(static fn (int $count): int => intdiv(100 * $count, $total), $counts);
        $rests = array_map(static fn (int $count): int => (100 * $count) % $total, $counts);
        arsort($rests);

        foreach (\array_slice(array_keys($rests), 0, 100 - array_sum($percents)) as $key) {
            ++$percents[$key];
        }

        return $percents;
    }

    /** @return array<string, mixed>|null */
    private function darkSide(KondencFacts $facts): ?array
    {
        $name = array_key_first($facts->skipped);
        $skipped = null !== $name && $facts->skipped[$name] >= self::MIN_SKIPS
            ? ['name' => $name, 'times' => $facts->skipped[$name]]
            : null;

        $hollow = null;
        $months = $facts->fullMonths();
        if (\count($months) >= self::MIN_FULL_MONTHS && min($months) < max($months)) {
            $hollow = ['month' => (string) array_search(min($months), $months, true), 'sessions' => min($months)];
        }

        return null === $skipped && null === $hollow ? null : ['skipped' => $skipped, 'hollowMonth' => $hollow, 'months' => $months];
    }

    /**
     * Les badges n'ont pas de rétroactivité : une édition finie avant leur
     * lancement n'en a aucun, la carte les annonce à la place.
     *
     * Les dessins montrés prennent un badge de chaque famille à tour de rôle, le
     * titre d'abord : sinon neuf exploits récents cacheraient une médaille d'or.
     *
     * @return array<string, mixed>|null
     */
    private function badges(KondencFacts $facts): ?array
    {
        $launch = $facts->badgesLaunch;

        if (null !== $launch && (int) $launch->format('Y') > $facts->edition->year) {
            return ['launch' => $launch];
        }
        if ([] === $facts->badges) {
            return null;
        }

        $won = $facts->badges;
        usort($won, static fn (array $a, array $b): int => [$b['level'], $b['wonAt']] <=> [$a['level'], $a['wonAt']]);

        $families = [BadgeFamily::TITLE, BadgeFamily::FEAT, BadgeFamily::TIER, BadgeFamily::EVENT];
        $ranked = [];
        foreach ($families as $turn => $family) {
            $ofFamily = array_values(array_filter($won, static fn (array $fact): bool => $family === $fact['badge']->getFamily()));
            foreach ($ofFamily as $rank => $fact) {
                $ranked[$rank * \count($families) + $turn] = $fact;
            }
        }
        ksort($ranked);

        return ['count' => \count($won), 'shown' => \array_slice(array_values($ranked), 0, self::MAX_BADGES)];
    }

    /**
     * Le profil, et où le poser sur la croix : muscu contre endurance, régulier
     * contre par à-coups. Deux parts entre 0 et 1.
     *
     * @return array<string, mixed>|null
     */
    private function profile(KondencFacts $facts): ?array
    {
        $profile = $this->profiler->for($facts);
        if (null === $profile) {
            return null;
        }

        [$strength, $endurance] = $this->profiler->gymAndEndurance($facts);
        $weeks = $facts->weeks();

        return $profile + ['position' => [
            'endurance' => $endurance + $strength > 0 ? $endurance / ($endurance + $strength) : 0.5,
            'regularity' => $weeks['active'] / max(1, $weeks['total']),
        ]];
    }

    /** @return array<string, mixed> */
    private function recap(KondencFacts $facts): array
    {
        $profile = $this->profiler->for($facts);

        return [
            'year' => $facts->edition->year,
            'beta' => $facts->edition->beta,
            'sessions' => \count($facts->sessions),
            'records' => \count($facts->records),
            'tonnageKg' => $facts->tonnageKg,
            'meters' => array_sum(array_column($facts->sports, 'meters')),
            'gymSeconds' => array_sum($facts->gymSeconds),
            'exercise' => $this->exercise($facts),
            'profile' => null !== $profile ? $profile['label'] : null,
        ];
    }
}
