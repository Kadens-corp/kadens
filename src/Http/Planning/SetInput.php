<?php

declare(strict_types=1);

namespace App\Http\Planning;

use App\Enum\SetType;
use App\Http\LoggedSetInput;
use Symfony\Component\Validator\Constraints as Assert;

/** Une série prévue, une à une. L'ordre de la liste fait foi. */
final class SetInput
{
    public function __construct(
        #[Assert\Choice(callback: [LoggedSetInput::class, 'setTypes'], message: 'Type de série inconnu.')]
        public readonly string $type = 'normal',
        #[Assert\Range(min: 0, max: LoggedSetInput::MAX_REPS, notInRangeMessage: 'Le nombre de répétitions doit être compris entre {{ min }} et {{ max }}.')]
        public readonly ?int $reps = null,
        #[Assert\Range(min: 0, max: LoggedSetInput::MAX_WEIGHT_KG, notInRangeMessage: 'La charge doit être comprise entre {{ min }} et {{ max }} kg.')]
        public readonly ?float $weightKg = null,
        #[Assert\Range(min: 0, max: LoggedSetInput::MAX_DURATION_SECONDS, notInRangeMessage: 'La durée doit être comprise entre {{ min }} et {{ max }} secondes.')]
        public readonly ?int $durationSeconds = null,
    ) {
    }

    public function setType(): SetType
    {
        return SetType::from($this->type);
    }
}
