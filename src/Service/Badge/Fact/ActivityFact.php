<?php

declare(strict_types=1);

namespace App\Service\Badge\Fact;

use App\Enum\ActivityType;

/** Une sortie importée de la montre depuis le lancement (#145). */
final readonly class ActivityFact
{
    public function __construct(
        public int $id,
        public ?ActivityType $type,
        /** Début, heure de Paris. */
        public \DateTimeImmutable $moment,
        public ?int $distanceMeters,
        public ?int $movingSeconds,
        public ?int $elevationMeters,
    ) {
    }

    public function day(): string
    {
        return $this->moment->format('Y-m-d');
    }

    public function proof(): string
    {
        return 'activity:'.$this->id;
    }

    /** @param list<string> $types valeurs d'`ActivityType` ; vide = tous les sports */
    public function isOneOf(array $types): bool
    {
        return [] === $types || (null !== $this->type && \in_array($this->type->value, $types, true));
    }
}
