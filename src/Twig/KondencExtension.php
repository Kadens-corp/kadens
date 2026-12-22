<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Kondenc\KondencEdition;
use App\Service\Kondenc\KondencWindow;
use Twig\Attribute\AsTwigFunction;

/**
 * `kondenc_edition()` : l'édition ouverte en ce moment, ou `null` (#142). Le menu
 * du compte y mène tant que la fenêtre est ouverte, bannière lue ou pas.
 */
final class KondencExtension
{
    public function __construct(private readonly KondencWindow $window)
    {
    }

    #[AsTwigFunction('kondenc_edition')]
    public function edition(): ?KondencEdition
    {
        return $this->window->current();
    }
}
