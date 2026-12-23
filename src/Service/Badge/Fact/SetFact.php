<?php

declare(strict_types=1);

namespace App\Service\Badge\Fact;

/**
 * Une série de travail de la partie « Entraînement », la seule matière des
 * badges de salle (#145) : échauffement et retour au calme exclus, série non
 * chiffrée exclue (`LoggedSet::countsAsWorking()`), exercice sauté exclu.
 */
final readonly class SetFact
{
    /**
     * @param list<string> $areas zones de l'exercice (`TargetArea`)
     */
    public function __construct(
        public ?int $exerciseId,
        public ?string $refKey,
        public ?int $reps,
        public ?float $weightKg,
        public ?int $durationSeconds,
        public array $areas,
    ) {
    }

    public function tonnageKg(): float
    {
        return ($this->weightKg ?? 0) > 0 && ($this->reps ?? 0) > 0 ? (float) $this->weightKg * (int) $this->reps : 0.0;
    }

    public function isLoaded(): bool
    {
        return ($this->weightKg ?? 0) > 0 && ($this->reps ?? 0) > 0;
    }

    /** @param list<string> $refKeys */
    public function isOneOf(array $refKeys): bool
    {
        return null !== $this->refKey && \in_array($this->refKey, $refKeys, true);
    }
}
