<?php

declare(strict_types=1);

namespace App\Controller\Dev;

use App\Service\Badge\BadgePreview;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * **Développement seulement** : tous les badges du catalogue (#145), secrets
 * compris, rejoués par le vrai écran de déblocage. Le pendant de l'écran
 * `dev-badges` du mobile.
 *
 * Ni la route ni le service n'existent en prod (`env`, `When`). Rien n'est
 * gagné ni écrit, et « Continuer » ne poste rien à la dernière scène.
 *
 * Tout l'état est dans l'URL : `family` filtre, `from` joue la suite à partir
 * de ce rang, `still` montre l'état final sans animation.
 */
#[When('dev')]
#[When('test')]
final class BadgePreviewController extends AbstractController
{
    private const FILTERS = ['all' => 'Tous', 'tier' => 'Paliers', 'feat' => 'Exploits', 'event' => 'Événements', 'title' => 'Titres', 'secret' => 'Secrets'];

    #[Route('/_dev/badges', name: 'app_dev_badges', methods: ['GET'], env: ['dev', 'test'])]
    public function index(Request $request, BadgePreview $preview): Response
    {
        $filter = $request->query->getString('family');
        $filter = isset(self::FILTERS[$filter]) ? $filter : 'all';

        $items = array_values(array_filter($preview->all(), static fn (array $item): bool => match ($filter) {
            'all' => true,
            'secret' => $item['secret'],
            default => $item['family'] === $filter,
        }));

        $from = $request->query->has('from') ? max(0, $request->query->getInt('from')) : null;

        return $this->render('dev/badges.html.twig', [
            'filters' => self::FILTERS,
            'filter' => $filter,
            'still' => $request->query->getBoolean('still'),
            'items' => $items,
            'from' => null !== $from && $from < \count($items) ? $from : null,
        ]);
    }
}
