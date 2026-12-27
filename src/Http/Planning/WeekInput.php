<?php

declare(strict_types=1);

namespace App\Http\Planning;

use Symfony\Component\Validator\Constraints as Assert;

/** Sept jours, lundi d'abord. Une semaine sans aucune séance peut arriver sans `days`. */
final class WeekInput
{
    /**
     * @param list<list<SessionInput>> $days
     */
    public function __construct(
        #[Assert\Count(max: 7, maxMessage: 'Une semaine a sept jours.')]
        #[Assert\Valid]
        public readonly array $days = [],
    ) {
    }
}
