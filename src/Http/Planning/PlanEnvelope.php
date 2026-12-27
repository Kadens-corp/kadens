<?php

declare(strict_types=1);

namespace App\Http\Planning;

use Symfony\Component\Validator\Constraints as Assert;

/** `baseRevision` : la version que le téléphone a modifiée. Absente, le plan est nouveau. */
final class PlanEnvelope
{
    public function __construct(
        #[Assert\NotNull(message: 'Il manque le plan.')]
        #[Assert\Valid]
        public readonly ?PlanInput $plan = null,
        public readonly ?string $baseRevision = null,
    ) {
    }
}
