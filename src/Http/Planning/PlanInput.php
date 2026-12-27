<?php

declare(strict_types=1);

namespace App\Http\Planning;

use Symfony\Component\Validator\Constraints as Assert;

final class PlanInput
{
    public const int MAX_WEEKS = 52;

    /**
     * @param list<WeekInput> $weeks
     * @param list<int>       $goals
     */
    public function __construct(
        #[Assert\NotBlank(message: 'Le plan n\'a pas de nom.')]
        #[Assert\Length(max: 255, maxMessage: 'Le nom du plan ne peut pas dépasser {{ limit }} caractères.')]
        public readonly string $name = '',
        #[Assert\Count(min: 1, max: self::MAX_WEEKS, minMessage: 'Un plan a au moins une semaine.', maxMessage: 'Un plan ne peut pas dépasser {{ limit }} semaines.')]
        #[Assert\Valid]
        public readonly array $weeks = [],
        #[Assert\Length(max: 20_000)]
        public readonly string $description = '',
        #[Assert\Length(max: 20_000)]
        public readonly string $notes = '',
        #[Assert\Count(max: 100)]
        #[Assert\All([new Assert\Type('integer')])]
        public readonly array $goals = [],
        /** Pour qui, à la création seulement. `null` : pour soi. */
        public readonly ?int $athlete = null,
    ) {
    }
}
