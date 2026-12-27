<?php

declare(strict_types=1);

namespace App\Http\Planning;

use Symfony\Component\Validator\Constraints as Assert;

/** La photo en base64 : le client n'envoie que du JSON. Quatre caractères pour trois octets. */
final class ExerciseImageInput
{
    public function __construct(
        #[Assert\NotBlank(message: 'Il manque la photo.')]
        #[Assert\Length(max: 4_194_304, maxMessage: 'Image trop lourde (3 Mo au plus).')]
        public readonly string $jpeg = '',
    ) {
    }
}
