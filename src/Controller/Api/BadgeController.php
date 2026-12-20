<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Http\ApiJson;
use App\Service\Badge\BadgeShelf;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `GET /api/badges` — la vitrine des badges pour le téléphone (#145) : la même
 * que l'onglet « Badges » du profil web, lue sur `BadgeShelf`, dessins compris.
 *
 * Hors du bootstrap, et c'est voulu : avec ses dessins, la vitrine pèse
 * quelques centaines de Ko, et elle ne bouge qu'au gain d'un badge. Elle porte
 * donc un **ETag** (empreinte du corps) : le téléphone renvoie le sien en
 * `If-None-Match` et reçoit un `304` vide tant que rien n'a changé.
 *
 * Les secrets suivent la règle du web : un secret pas encore trouvé n'est qu'un
 * nombre (`secretsLeft`) et un cachet générique (`seal`).
 */
final class BadgeController extends AbstractController
{
    #[Route('/api/badges', name: 'api_badges', methods: ['GET'])]
    public function __invoke(Request $request, BadgeShelf $shelf): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $body = $shelf->isEnabled() ? self::serialize($shelf->for($user)) : ['enabled' => false];
        $response = ApiJson::response($body);
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->setPrivate();
        $response->isNotModified($request);

        return $response;
    }

    /**
     * @param array<string, mixed> $shelf
     *
     * @return array<string, mixed>
     */
    private static function serialize(array $shelf): array
    {
        $card = static fn (array $c): array => [
            'key' => $c['badge']->getBadgeKey(),
            'family' => $c['badge']->getFamily()->value,
            'name' => $c['badge']->getName(),
            'description' => $c['badge']->getDescription(),
            'earned' => $c['earned'],
            'level' => $c['level'],
            'label' => $c['label'],
            'date' => $c['date']?->format(\DATE_ATOM),
            'levels' => array_map(static fn (array $l): array => [
                'label' => $l['label'],
                'date' => $l['date']?->format(\DATE_ATOM),
            ], $c['levels']),
            'progress' => $c['progress'],
            'svg' => $c['svg'],
        ];

        $locked = [];
        foreach ($shelf['locked'] as $family => $cards) {
            $locked[] = ['family' => $family, 'badges' => array_map($card, $cards)];
        }

        return [
            'enabled' => true,
            'titlesHeld' => $shelf['titlesHeld'],
            'secretsLeft' => $shelf['secretsLeft'],
            'seal' => $shelf['seals'][0] ?? null,
            'leagues' => array_map(static fn (array $league): array => [
                'name' => $league['league']->getName(),
                'active' => $league['active'],
                'titles' => array_map(static fn (array $t): array => [
                    'key' => $t['badge']->getBadgeKey(),
                    'name' => $t['badge']->getName(),
                    'description' => $t['badge']->getDescription(),
                    'state' => $t['state'],
                    'holder' => $t['holder']?->getDisplayName(),
                    'value' => $t['value'],
                    'since' => $t['since']?->format(\DATE_ATOM),
                    'svg' => $t['svg'],
                ], $league['titles']),
                'former' => array_map(static fn (array $f): array => [
                    'name' => $f['badge']->getName(),
                    'value' => $f['value'],
                    'since' => $f['since']->format(\DATE_ATOM),
                    'until' => $f['until']->format(\DATE_ATOM),
                ], $league['former']),
            ], $shelf['leagues']),
            'earned' => array_map($card, $shelf['earned']),
            'locked' => $locked,
        ];
    }
}
