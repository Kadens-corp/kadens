<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Badge\BadgeCelebrations;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `pending_badges(app.user)` : les déblocages à fêter sur la page où l'on
 * arrive (#145), lus par `base.html.twig`.
 */
final class BadgeExtension extends AbstractExtension
{
    public function __construct(private readonly BadgeCelebrations $celebrations)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('pending_badges', $this->celebrations->pending(...)),
        ];
    }
}
