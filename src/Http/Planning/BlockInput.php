<?php

declare(strict_types=1);

namespace App\Http\Planning;

use App\Enum\BlockRole;
use Symfony\Component\Validator\Constraints as Assert;

final class BlockInput
{
    /**
     * @param list<StepInput> $exercises
     */
    public function __construct(
        #[Assert\Choice(callback: [self::class, 'roles'], message: 'Rôle de bloc inconnu.')]
        public readonly string $role = 'main',
        #[Assert\Range(min: 1, max: 100, notInRangeMessage: 'Le nombre de tours doit être compris entre {{ min }} et {{ max }}.')]
        public readonly int $rounds = 1,
        #[Assert\Length(max: 255)]
        public readonly string $label = '',
        #[Assert\Count(max: 100, maxMessage: 'Un bloc ne peut pas porter plus de {{ limit }} exercices.')]
        #[Assert\Valid]
        public readonly array $exercises = [],
    ) {
    }

    /**
     * @return list<string>
     */
    public static function roles(): array
    {
        return array_column(BlockRole::cases(), 'value');
    }

    public function blockRole(): BlockRole
    {
        return BlockRole::from($this->role);
    }
}
