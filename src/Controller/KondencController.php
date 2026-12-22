<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Badge\PageVisits;
use App\Service\Kondenc\KondencCards;
use App\Service\Kondenc\KondencFactsLoader;
use App\Service\Kondenc\KondencVisuals;
use App\Service\Kondenc\KondencWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Le KondenC (#142), le récap de l'année. Une page, rendue en entier, calculée à
 * la lecture : rien n'est figé, et hors de sa fenêtre elle n'existe pas (404).
 *
 * Chacun lit le sien : aucune adresse ne désigne quelqu'un d'autre.
 */
final class KondencController extends AbstractController
{
    /** La clé de la page dans les visites (`PageVisits`). */
    private const string VISIT = 'kondenc';

    #[Route('/kondenc', name: 'app_kondenc', methods: ['GET'])]
    public function show(
        Request $request,
        KondencWindow $window,
        KondencFactsLoader $loader,
        KondencCards $cards,
        KondencVisuals $visuals,
        PageVisits $visits,
    ): Response {
        /** @var User $user */
        $user = $this->getUser();
        $edition = $window->current() ?? throw $this->createNotFoundException('Le KondenC est fermé.');

        // Turbo précharge au survol : survoler le lien n'est pas ouvrir la page.
        if ('prefetch' !== $request->headers->get('X-Sec-Purpose')) {
            $visits->record($user, self::VISIT);
        }

        $list = $cards->for($loader->load($user, $edition));

        return $this->render('kondenc/show.html.twig', [
            'edition' => $edition,
            'cards' => $list,
            'visuals' => $visuals->for($user, $list),
        ]);
    }
}
