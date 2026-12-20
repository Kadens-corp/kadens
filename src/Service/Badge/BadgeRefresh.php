<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\BadgeAward;
use App\Entity\League;
use App\Entity\TitleReign;
use App\Entity\User;
use App\Repository\LeagueMembershipRepository;
use App\Repository\LeagueRepository;
use App\Repository\UserRepository;

/**
 * Le point d'entrée unique du recalcul des badges (#145) : les badges
 * personnels des comptes touchés, puis les titres de leurs ligues (un record
 * de l'un change le détenteur pour tous).
 *
 * Appelé par la fin de séance (web et mobile), l'import Intervals et le cron
 * quotidien, qui revérifie tout le monde : anniversaires, révocations, titre
 * du mois.
 */
final class BadgeRefresh
{
    public function __construct(
        private readonly BadgeAwarder $awarder,
        private readonly TitleKeeper $titles,
        private readonly BadgeClock $clock,
        private readonly UserRepository $users,
        private readonly LeagueRepository $leagues,
        private readonly LeagueMembershipRepository $memberships,
    ) {
    }

    /**
     * @param list<User> $users
     *
     * @return array{users: int, awarded: int, titles: int, newAwards: list<BadgeAward>, newReigns: list<TitleReign>}
     */
    public function refresh(array $users): array
    {
        if (!$this->clock->isEnabled() || [] === $users) {
            return ['users' => 0, 'awarded' => 0, 'titles' => 0, 'newAwards' => [], 'newReigns' => []];
        }

        $newAwards = [];
        $leagues = [];
        foreach ($users as $user) {
            array_push($newAwards, ...$this->awarder->sync($user));
            foreach ($this->memberships->findBy(['user' => $user]) as $membership) {
                $leagues[(int) $membership->getLeague()->getId()] = $membership->getLeague();
            }
        }

        $newReigns = $this->syncLeagues(array_values($leagues));

        return [
            'users' => \count($users),
            'awarded' => \count($newAwards),
            'titles' => \count($newReigns),
            'newAwards' => $newAwards,
            'newReigns' => $newReigns,
        ];
    }

    /** @return array{users: int, awarded: int, titles: int, newAwards: list<BadgeAward>, newReigns: list<TitleReign>} */
    public function all(): array
    {
        if (!$this->clock->isEnabled()) {
            return ['users' => 0, 'awarded' => 0, 'titles' => 0, 'newAwards' => [], 'newReigns' => []];
        }

        $users = $this->users->findAll();
        $newAwards = [];
        foreach ($users as $user) {
            array_push($newAwards, ...$this->awarder->sync($user));
        }
        $newReigns = $this->syncLeagues($this->leagues->findAll());

        return [
            'users' => \count($users),
            'awarded' => \count($newAwards),
            'titles' => \count($newReigns),
            'newAwards' => $newAwards,
            'newReigns' => $newReigns,
        ];
    }

    /**
     * @param list<League> $leagues
     *
     * @return list<TitleReign>
     */
    private function syncLeagues(array $leagues): array
    {
        $reigns = [];
        foreach ($leagues as $league) {
            array_push($reigns, ...$this->titles->sync($league));
        }

        return $reigns;
    }
}
