<?php

declare(strict_types=1);

namespace App\Service\Badge\Fact;

/**
 * Une séance faite et **qualifiante**, depuis le lancement, telle que les
 * règles de badges la lisent (#145). Les séances qui ne qualifient pas ne
 * parviennent jamais jusqu'ici (`QualifyingSession`).
 */
final readonly class SessionFact
{
    /**
     * @param list<SetFact> $sets       séries de travail de la partie « Entraînement »
     * @param list<int>     $activityIds sorties importées rattachées
     */
    public function __construct(
        public int $id,
        public string $uuid,
        /** Début réel, heure de Paris : `startedAt`, sinon la première série. Null = inconnu. */
        public ?\DateTimeImmutable $moment,
        /** Le moment du fait pour dater un gain : le début réel, sinon la date prévue à midi. */
        public \DateTimeImmutable $at,
        /** Durée suivie en direct, bornée à la dernière série (une séance oubliée en fond ne compte pas). */
        public ?int $liveSeconds,
        public ?int $feeling,
        /** Racine de la lignée de la séance prévue : « la même séance », même renommée. */
        public ?int $workoutRootId,
        /** Le jour (Paris) de la séance d'ami copiée, si c'en est une copie. */
        public ?string $copiedFromDay,
        public array $sets,
        public array $activityIds,
    ) {
    }

    /** Le jour de la séance à Paris (Y-m-d). */
    public function day(): string
    {
        return $this->at->format('Y-m-d');
    }

    public function proof(): string
    {
        return $this->uuid;
    }

    public function tonnageKg(): float
    {
        return array_sum(array_map(static fn (SetFact $s): float => $s->tonnageKg(), $this->sets));
    }

    public function isStrength(): bool
    {
        return [] !== $this->sets;
    }

    /** @return list<int> */
    public function distinctExerciseIds(): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (SetFact $s): ?int => $s->exerciseId, $this->sets), static fn (?int $id): bool => null !== $id)));
    }
}
