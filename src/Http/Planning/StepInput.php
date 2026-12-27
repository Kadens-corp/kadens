<?php

declare(strict_types=1);

namespace App\Http\Planning;

use App\Enum\PrescriptionType;
use App\Http\LoggedSetInput;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Un exercice prescrit. `exercise` est la clé de l'exercice (`Exercise::getKey`).
 *
 * `linked` : enchaîné avec la ligne du dessus. Le numéro de superset du site s'en
 * déduit, il ne se transporte pas.
 */
final class StepInput
{
    /** Mille kilomètres : une faute d'unité, pas une séance. */
    public const int MAX_METERS = 1_000_000;

    /**
     * @param list<SetInput> $detailed
     */
    public function __construct(
        #[Assert\NotBlank(message: 'Il manque l\'exercice d\'une ligne.')]
        #[Assert\Length(max: 128)]
        public readonly string $exercise = '',
        #[Assert\Choice(callback: [self::class, 'types'], message: 'Type d\'effort inconnu.')]
        public readonly string $type = 'sets_reps',
        #[Assert\Range(min: 0, max: 100, notInRangeMessage: 'Le nombre de séries doit être compris entre {{ min }} et {{ max }}.')]
        public readonly ?int $sets = null,
        #[Assert\Range(min: 0, max: LoggedSetInput::MAX_REPS, notInRangeMessage: 'Le nombre de répétitions doit être compris entre {{ min }} et {{ max }}.')]
        public readonly ?int $reps = null,
        #[Assert\Range(min: 0, max: LoggedSetInput::MAX_WEIGHT_KG, notInRangeMessage: 'La charge doit être comprise entre {{ min }} et {{ max }} kg.')]
        public readonly ?float $weightKg = null,
        #[Assert\Range(min: 0, max: LoggedSetInput::MAX_DURATION_SECONDS, notInRangeMessage: 'La durée doit être comprise entre {{ min }} et {{ max }} secondes.')]
        public readonly ?int $durationSeconds = null,
        #[Assert\Range(min: 0, max: self::MAX_METERS, notInRangeMessage: 'La distance doit être comprise entre {{ min }} et {{ max }} mètres.')]
        public readonly ?int $distanceMeters = null,
        #[Assert\Range(min: 1, max: LoggedSetInput::MAX_DURATION_SECONDS, notInRangeMessage: 'L\'allure est hors de portée.')]
        public readonly ?int $paceSecondsPerKm = null,
        #[Assert\Range(min: 0, max: 10_000, notInRangeMessage: 'L\'objectif de répétitions doit être compris entre {{ min }} et {{ max }}.')]
        public readonly ?int $targetReps = null,
        #[Assert\Range(min: 0, max: LoggedSetInput::MAX_DURATION_SECONDS, notInRangeMessage: 'Le temps limite doit être compris entre {{ min }} et {{ max }} secondes.')]
        public readonly ?int $capSeconds = null,
        #[Assert\Range(min: 1, max: 5, notInRangeMessage: 'La zone va de {{ min }} à {{ max }}.')]
        public readonly ?int $zone = null,
        #[Assert\Range(min: 1, max: 10, notInRangeMessage: 'L\'effort visé va de {{ min }} à {{ max }}.')]
        public readonly ?int $rpe = null,
        #[Assert\Range(min: 0, max: 3600, notInRangeMessage: 'Le repos doit être compris entre {{ min }} et {{ max }} secondes.')]
        public readonly ?int $restSeconds = null,
        #[Assert\Length(max: 5000)]
        public readonly string $notes = '',
        public readonly bool $linked = false,
        #[Assert\Count(max: 100, maxMessage: 'Un exercice ne peut pas porter plus de {{ limit }} séries.')]
        #[Assert\Valid]
        public readonly array $detailed = [],
    ) {
    }

    /**
     * @return list<string>
     */
    public static function types(): array
    {
        return array_column(PrescriptionType::cases(), 'value');
    }

    public function prescriptionType(): PrescriptionType
    {
        return PrescriptionType::from($this->type);
    }
}
