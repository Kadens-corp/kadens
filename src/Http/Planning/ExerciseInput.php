<?php

declare(strict_types=1);

namespace App\Http\Planning;

use App\Enum\ActivityType;
use App\Enum\TargetArea;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Un exercice créé ou corrigé depuis Kadens Plan. */
final class ExerciseInput
{
    /**
     * @param list<string> $targetAreas
     * @param list<string> $primaryAreas
     */
    public function __construct(
        #[Assert\NotBlank(message: 'L\'exercice n\'a pas de nom.')]
        #[Assert\Length(max: 255, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.')]
        public readonly string $name = '',
        #[Assert\Length(max: 255, maxMessage: 'Le nom anglais ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $nameEn = null,
        #[Assert\Choice(callback: [self::class, 'activities'], message: 'Activité inconnue.')]
        public readonly string $activity = 'gym',
        #[Assert\Choice(callback: [self::class, 'areas'], multiple: true, multipleMessage: 'Muscle inconnu.')]
        public readonly array $targetAreas = [],
        #[Assert\Choice(callback: [self::class, 'areas'], multiple: true, multipleMessage: 'Muscle inconnu.')]
        public readonly array $primaryAreas = [],
        #[Assert\Length(max: 20_000)]
        public readonly ?string $description = null,
        #[Assert\Length(max: 255)]
        #[Assert\Url(message: 'Le lien de la vidéo n\'est pas valide.', requireTld: true)]
        public readonly ?string $videoUrl = null,
    ) {
    }

    #[Assert\Callback]
    public function primaryIsTargeted(ExecutionContextInterface $context): void
    {
        if ([] !== array_diff($this->primaryAreas, $this->targetAreas)) {
            $context->buildViolation('Un muscle principal doit faire partie des muscles travaillés.')->atPath('primaryAreas')->addViolation();
        }
    }

    /**
     * @return list<string>
     */
    public static function activities(): array
    {
        return array_column(ActivityType::cases(), 'value');
    }

    /**
     * @return list<string>
     */
    public static function areas(): array
    {
        return array_column(TargetArea::cases(), 'value');
    }

    /**
     * @param list<string> $areas
     *
     * @return list<TargetArea>
     */
    public static function toAreas(array $areas): array
    {
        return array_map(TargetArea::from(...), $areas);
    }
}
