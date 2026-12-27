<?php

declare(strict_types=1);

namespace App\Http\Planning;

use Symfony\Component\Validator\Constraints as Assert;

final class GiveInput
{
    public function __construct(
        #[Assert\NotNull(message: 'Choisis un de tes athlètes.')]
        public readonly ?int $athlete = null,
        /** Garder le sien et lui en donner une copie. */
        public readonly bool $keep = true,
    ) {
    }
}
