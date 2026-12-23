<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use App\Service\StatsPeriod;

/**
 * Une édition du KondenC (#142) : l'année racontée, et la fenêtre de
 * statistiques qui la porte.
 */
final readonly class KondencEdition
{
    public function __construct(
        public int $year,
        public StatsPeriod $period,
        /** L'année n'est pas finie : ses chiffres bougent encore. */
        public bool $ongoing,
        /** Édition bêta : l'écran le dit, la fonctionnalité n'est pas finie. */
        public bool $beta,
    ) {
    }
}
