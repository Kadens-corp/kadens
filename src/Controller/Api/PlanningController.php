<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Http\ApiJson;
use App\Service\PlanningPayload;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `GET /api/planning` : de quoi composer un plan hors réseau (Kadens Plan).
 *
 * Lecture seule et scopée sur le porteur du jeton, donc sans voter : la requête
 * ne désigne aucune ressource.
 */
final class PlanningController extends AbstractController
{
    #[Route('/api/planning', name: 'api_planning', methods: ['GET'])]
    public function __invoke(PlanningPayload $payload): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return ApiJson::response($payload->build($user));
    }
}
