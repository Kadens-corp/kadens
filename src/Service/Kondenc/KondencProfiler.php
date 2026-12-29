<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use App\Enum\ActivityType;
use App\Enum\KondencProfile;
use App\Enum\TargetArea;
use App\Enum\TargetRegion;

/**
 * Le profil de l'année (#142) : **le trait le plus marqué l'emporte**.
 *
 * Chaque trait est une mesure, avec un seuil où il commence à se voir et un
 * plafond où il est caricatural. Son score est sa position entre les deux : c'est
 * ce qui rend comparables une part de séries et un nombre d'exercices. Rien au
 * dessus d'un seuil, c'est Le Couteau suisse.
 *
 * Les seuils sont des réglages, posés sur les données des membres : les changer
 * ne casse rien. Un trait qui n'a pas assez de matière ne concourt
 * pas, trois séances ne font pas une habitude.
 *
 * @phpstan-type Trait array{score: float, proof: string}
 * @phpstan-type ProfileResult array{profile: KondencProfile, label: string, proof: string, scores: array<string, float>}
 */
final readonly class KondencProfiler
{
    /** Jusqu'à combien de répétitions une série chargée est « lourde ». */
    public const int HEAVY_REPS = 5;

    /** Sous ce nombre de séances, pas de profil du tout. */
    private const int MIN_SESSIONS = 10;

    private const int SHORT_SESSION_SECONDS = 3600;
    private const int LONG_SESSION_SECONDS = 5400;

    private const int TOP_EXERCISES = 5;

    /** Sous cette part du meilleur mois, un mois est un creux. */
    private const float HOLLOW_MONTH = 0.25;

    /** @return ProfileResult|null */
    public function for(KondencFacts $facts): ?array
    {
        if (\count($facts->sessions) < self::MIN_SESSIONS) {
            return null;
        }

        $winner = KondencProfile::SWISS_KNIFE;
        $proof = \sprintf('%d séances, un peu de tout', \count($facts->sessions));
        $best = 0.0;
        $scores = [];

        foreach (KondencProfile::cases() as $profile) {
            $trait = $this->trait($profile, $facts);
            if (null === $trait) {
                continue;
            }

            $scores[$profile->value] = round($trait['score'], 2);
            if ($trait['score'] > $best) {
                [$winner, $proof, $best] = [$profile, $trait['proof'], $trait['score']];
            }
        }

        return ['profile' => $winner, 'label' => $winner->getLabel($facts->sex), 'proof' => $proof, 'scores' => $scores];
    }

    /** @return Trait|null null quand le trait ne se voit pas, ou manque de matière */
    private function trait(KondencProfile $profile, KondencFacts $facts): ?array
    {
        return match ($profile) {
            KondencProfile::TANK => $this->tank($facts),
            KondencProfile::ICE_CREAM => $this->bodyShare($facts, TargetRegion::UPPER_BODY, 0.70, 0.90, 'le haut du corps'),
            // Seuil plus bas : le haut compte huit zones, le bas six.
            KondencProfile::T_REX => $this->bodyShare($facts, TargetRegion::LOWER_BODY, 0.60, 0.80, 'le bas du corps'),
            KondencProfile::FREE_ELECTRON => $this->freeElectron($facts),
            KondencProfile::CONCIERGE => $this->sessionLength($facts, static fn (int $s): bool => $s >= self::LONG_SESSION_SECONDS, 0.50, 0.90, 'font 1 h 30 ou plus'),
            KondencProfile::HURRIED => $this->sessionLength($facts, static fn (int $s): bool => $s <= self::SHORT_SESSION_SECONDS, 0.70, 0.95, 'font une heure ou moins'),
            KondencProfile::RELENTLESS => $this->relentless($facts),
            KondencProfile::FAITHFUL => $this->faithful($facts),
            KondencProfile::JACK_OF_ALL => $this->jackOfAll($facts),
            KondencProfile::HYBRID => $this->hybrid($facts),
            KondencProfile::DIESEL => $this->diesel($facts),
            KondencProfile::SWITCH => $this->switch($facts),
            KondencProfile::METRONOME => $this->metronome($facts),
            KondencProfile::SWISS_KNIFE => null,
        };
    }

    /** @return Trait|null */
    private function tank(KondencFacts $facts): ?array
    {
        $loaded = array_sum(array_column($facts->exerciseSessions, 'loadedSets'));
        if ($loaded < 100) {
            return null;
        }
        $share = array_sum(array_column($facts->exerciseSessions, 'heavySets')) / $loaded;

        return $this->score($share, 0.35, 0.70, \sprintf('%d %% de tes séries à %d reps ou moins', $this->percent($share), self::HEAVY_REPS));
    }

    /** @return Trait|null */
    private function bodyShare(KondencFacts $facts, TargetRegion $region, float $threshold, float $ceiling, string $label): ?array
    {
        $mine = 0.0;
        $total = 0.0;
        foreach ($facts->setsByArea as $area => $count) {
            $of = TargetRegion::of(TargetArea::from($area));
            // Haut contre bas : le tronc et le corps entier ne départagent rien.
            if (TargetRegion::UPPER_BODY === $of || TargetRegion::LOWER_BODY === $of) {
                $total += $count;
                $mine += $of === $region ? $count : 0.0;
            }
        }

        if ($total < 100) {
            return null;
        }
        $share = $mine / $total;

        return $this->score($share, $threshold, $ceiling, \sprintf('%d %% de tes séries pour %s', $this->percent($share), $label));
    }

    /** @return Trait|null */
    private function freeElectron(KondencFacts $facts): ?array
    {
        $plan = $facts->plan;
        $done = $plan['held'] + $plan['exceeded'] + $plan['lightened'] + $plan['offProgram'];
        if ($plan['sessions'] < self::MIN_SESSIONS || 0 === $done) {
            return null;
        }

        return $this->score($plan['offProgram'] / $done, 0.25, 0.60, \sprintf('%d exos hors programme', $plan['offProgram']));
    }

    /**
     * @param callable(int): bool $matches
     *
     * @return Trait|null
     */
    private function sessionLength(KondencFacts $facts, callable $matches, float $threshold, float $ceiling, string $label): ?array
    {
        $timed = \count($facts->gymSeconds);
        if ($timed < self::MIN_SESSIONS) {
            return null;
        }
        $share = \count(array_filter($facts->gymSeconds, $matches)) / $timed;

        return $this->score($share, $threshold, $ceiling, \sprintf('%d %% de tes séances de salle %s', $this->percent($share), $label));
    }

    /** @return Trait|null */
    private function relentless(KondencFacts $facts): ?array
    {
        $sessions = $this->loggedSessions($facts);
        if ($sessions < self::MIN_SESSIONS) {
            return null;
        }
        $perSession = array_sum(array_column($facts->exerciseSessions, 'workingSets')) / $sessions;

        return $this->score($perSession, 25, 40, \sprintf('%d séries par séance', round($perSession)));
    }

    /** @return Trait|null */
    private function faithful(KondencFacts $facts): ?array
    {
        $sets = array_map(static fn (array $rows): int => array_sum(array_column($rows, 'workingSets')), $facts->byExercise());
        // Avec moins du double, le top 5 pèse lourd par construction.
        if ($this->loggedSessions($facts) < self::MIN_SESSIONS || \count($sets) < 2 * self::TOP_EXERCISES) {
            return null;
        }
        rsort($sets);
        $share = array_sum(\array_slice($sets, 0, self::TOP_EXERCISES)) / array_sum($sets);

        return $this->score($share, 0.50, 0.80, \sprintf('%d %% de tes séries sur %d exos', $this->percent($share), self::TOP_EXERCISES));
    }

    /** @return Trait|null */
    private function jackOfAll(KondencFacts $facts): ?array
    {
        $exercises = \count($facts->byExercise());

        return $this->score($exercises, 80, 140, \sprintf('%d exos différents', $exercises));
    }

    /** @return Trait|null */
    private function hybrid(KondencFacts $facts): ?array
    {
        [$gym, $endurance] = $this->gymAndEndurance($facts);
        if (min($gym, $endurance) < self::MIN_SESSIONS) {
            return null;
        }

        return $this->score(min($gym, $endurance) / ($gym + $endurance), 0.35, 0.50, \sprintf('%d séances de muscu, %d d\'endurance', $gym, $endurance));
    }

    /** @return Trait|null */
    private function diesel(KondencFacts $facts): ?array
    {
        [$gym, $endurance] = $this->gymAndEndurance($facts);
        if ($endurance < self::MIN_SESSIONS) {
            return null;
        }
        $share = $endurance / ($gym + $endurance);

        return $this->score($share, 0.70, 0.95, \sprintf('%d %% de tes séances en endurance', $this->percent($share)));
    }

    /** @return Trait|null */
    private function switch(KondencFacts $facts): ?array
    {
        $months = $facts->fullMonths();
        if (\count($months) < 4 || max($months) < 8) {
            return null;
        }
        $hollow = \count(array_filter($months, static fn (int $n): bool => $n <= max($months) * self::HOLLOW_MONTH));

        return $this->score($hollow / \count($months), 0.20, 0.60, \sprintf('Jusqu\'à %d séances par mois, et %d mois presque à l\'arrêt', max($months), $hollow));
    }

    /** @return Trait|null */
    private function metronome(KondencFacts $facts): ?array
    {
        $weeks = $facts->weeks();
        if ($weeks['total'] < 8) {
            return null;
        }

        return $this->score($weeks['active'] / $weeks['total'], 0.90, 1.0, \sprintf('%d semaines actives sur %d', $weeks['active'], $weeks['total']));
    }

    /** @return Trait|null */
    private function score(float $value, float $threshold, float $ceiling, string $proof): ?array
    {
        return $value < $threshold ? null : [
            // Pile au seuil, le trait se voit déjà : il doit battre l'absence de trait.
            'score' => max(0.01, min(1.0, ($value - $threshold) / ($ceiling - $threshold))),
            'proof' => $proof,
        ];
    }

    private function percent(float $share): int
    {
        return (int) round($share * 100);
    }

    private function loggedSessions(KondencFacts $facts): int
    {
        return \count(array_unique(array_column($facts->exerciseSessions, 'scheduledId')));
    }

    /** @return array{int, int} */
    public function gymAndEndurance(KondencFacts $facts): array
    {
        $gym = 0;
        $endurance = 0;
        foreach ($facts->natures as $nature) {
            match ($nature) {
                ActivityType::GYM => ++$gym,
                ActivityType::RUNNING, ActivityType::CYCLING, ActivityType::SWIMMING => ++$endurance,
                default => null,
            };
        }

        return [$gym, $endurance];
    }
}
