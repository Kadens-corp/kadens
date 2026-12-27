<?php

declare(strict_types=1);

namespace App\Http\Planning;

use Symfony\Component\Validator\Constraints as Assert;

/** `startsOn` pour un plan, `date` pour une séance seule. `done` : déjà faite, à une date passée. */
final class CalendarInput
{
    public function __construct(
        #[Assert\Date(message: 'La date doit être au format AAAA-MM-JJ.')]
        public readonly ?string $startsOn = null,
        #[Assert\Date(message: 'La date doit être au format AAAA-MM-JJ.')]
        public readonly ?string $date = null,
        public readonly bool $done = false,
    ) {
    }
}
