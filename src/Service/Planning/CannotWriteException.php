<?php

declare(strict_types=1);

namespace App\Service\Planning;

/** Ce que le téléphone envoie ne peut pas s'écrire. Le message lui est montré tel quel. */
final class CannotWriteException extends \RuntimeException
{
}
