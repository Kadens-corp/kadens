<?php

declare(strict_types=1);

namespace App\Http\Planning;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Une séance, entière. Dans un plan, `id` est celui de la case ; dans la
 * bibliothèque, celui de la séance.
 *
 * `lineage` : la séance de bibliothèque dont celle-ci est une copie. Absent, la
 * séance est sa propre souche.
 */
final class SessionInput
{
    /**
     * @param list<BlockInput> $blocks
     */
    public function __construct(
        #[Assert\NotBlank(message: 'L\'identifiant de la séance est requis.')]
        #[Assert\Uuid(message: 'L\'identifiant de la séance doit être un UUID.')]
        public readonly string $id = '',
        #[Assert\NotBlank(message: 'Une séance n\'a pas de nom.')]
        #[Assert\Length(max: 255, maxMessage: 'Le nom d\'une séance ne peut pas dépasser {{ limit }} caractères.')]
        public readonly string $title = '',
        #[Assert\Length(max: 20_000)]
        public readonly string $description = '',
        #[Assert\Length(max: 20_000)]
        public readonly string $notes = '',
        #[Assert\Length(max: 20_000)]
        public readonly string $note = '',
        #[Assert\Count(max: 50, maxMessage: 'Une séance ne peut pas porter plus de {{ limit }} blocs.')]
        #[Assert\Valid]
        public readonly array $blocks = [],
        #[Assert\Uuid(message: 'La lignée de la séance doit être un UUID.')]
        public readonly ?string $lineage = null,
    ) {
    }

    public function uuid(): Uuid
    {
        return Uuid::fromString($this->id);
    }

    public function lineageUuid(): Uuid
    {
        return Uuid::fromString($this->lineage ?? $this->id);
    }
}
