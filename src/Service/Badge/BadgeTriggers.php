<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\User;

/**
 * Les comptes dont le réalisé a bougé pendant la requête (#145), à recalculer
 * avant qu'elle se termine (`BadgeTriggerListener`). Un seul recalcul par
 * compte et par requête, quel que soit le nombre de flush.
 */
final class BadgeTriggers
{
    /** @var array<int, User> */
    private array $pending = [];

    public function touch(?User $user): void
    {
        if (null !== $user && null !== $user->getId()) {
            $this->pending[$user->getId()] = $user;
        }
    }

    /** Déjà recalculé à la main (le `PUT` du mobile rend ses badges) : rien à refaire. */
    public function forget(User $user): void
    {
        unset($this->pending[(int) $user->getId()]);
    }

    /** @return list<User> les comptes en attente, et la file se vide */
    public function drain(): array
    {
        $users = array_values($this->pending);
        $this->pending = [];

        return $users;
    }
}
