<?php

declare(strict_types=1);

namespace App\Http\Planning;

use Symfony\Component\Validator\Constraints as Assert;

/** Une séance de la bibliothèque. `athlete` ne sert qu'à la création. */
final class SessionEnvelope
{
    public function __construct(
        #[Assert\NotNull(message: 'Il manque la séance.')]
        #[Assert\Valid]
        public readonly ?SessionInput $session = null,
        public readonly ?string $baseRevision = null,
        public readonly ?int $athlete = null,
    ) {
    }
}
