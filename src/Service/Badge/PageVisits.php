<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\User;
use Doctrine\DBAL\Connection;

/**
 * Note qu'une page a été ouverte aujourd'hui (#145), pour les badges de type
 * `visit`. Appelé par le contrôleur de la page, avec la clé que le catalogue
 * emploie (`params.page`).
 *
 * `INSERT IGNORE` et pas l'ORM : deux onglets ouverts en même temps écriraient
 * la même ligne, et une violation d'unicité fermerait l'EntityManager en plein
 * rendu. Il contourne donc le listener, d'où l'appel explicite à `touch()`.
 *
 * Turbo précharge un lien au survol : l'appelant n'appelle pas ce service pour
 * une requête qui porte `X-Sec-Purpose: prefetch`, survoler n'est pas ouvrir.
 */
final class PageVisits
{
    public function __construct(
        private readonly Connection $connection,
        private readonly BadgeClock $clock,
        private readonly BadgeTriggers $triggers,
    ) {
    }

    public function record(User $user, string $page): void
    {
        $now = $this->clock->now();
        $written = $this->connection->executeStatement(
            'INSERT IGNORE INTO page_visit (user_id, page, day, visited_at) VALUES (:user, :page, :day, :at)',
            [
                'user' => $user->getId(),
                'page' => $page,
                'day' => $now->format('Y-m-d'),
                'at' => $now->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'),
            ],
        );

        if ($written > 0) {
            $this->triggers->touch($user);
        }
    }
}
