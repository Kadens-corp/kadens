<?php

declare(strict_types=1);

namespace App\Controller\Dev;

use App\Entity\User;
use App\Service\Kondenc\KondencCards;
use App\Service\Kondenc\KondencFactsLoader;
use App\Service\Kondenc\KondencVisuals;
use App\Service\Kondenc\KondencWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * **Développement seulement** : son propre KondenC (#142). `badges=soon` montre la
 * carte qui annonce les badges au lieu de ceux qu'on a gagnés : en local ils sont
 * déjà lancés, et changer `APP_BADGES_LAUNCH` révoquerait les gains de test.
 *
 * Ouvert toute l'année, et rien n'est écrit : pas de visite, donc la bannière
 * reste. `card` n'en montre qu'une, `date` (AAAA-MM-JJ) se place un autre jour.
 */
#[When('dev')]
#[When('test')]
#[IsGranted('ROLE_USER')]
final class KondencPreviewController extends AbstractController
{
    #[Route('/_dev/kondenc', name: 'app_dev_kondenc', methods: ['GET'], env: ['dev', 'test'])]
    public function show(Request $request, KondencFactsLoader $loader, KondencCards $cards, KondencVisuals $visuals): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $request->query->getString('date'));
        $edition = (new KondencWindow($day ? $day->setTime(12, 0) : null, 'on'))->current() ?? throw $this->createNotFoundException();

        $facts = $loader->load($user, $edition);
        if ('soon' === $request->query->getString('badges')) {
            $facts = $facts->withBadgesLaunch(new \DateTimeImmutable(\sprintf('%d-01-01', $edition->year + 1)));
        }
        $only = $request->query->getString('card');
        $list = array_values(array_filter(
            $cards->for($facts),
            static fn (array $item): bool => '' === $only || $item['card']->value === $only,
        ));

        return $this->render('kondenc/show.html.twig', [
            'edition' => $edition,
            'cards' => $list,
            'visuals' => $visuals->for($user, $list),
        ]);
    }
}
