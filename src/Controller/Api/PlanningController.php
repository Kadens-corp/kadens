<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Http\ApiJson;
use App\Repository\UserRepository;
use App\Service\CoachingResolver;
use App\Service\PlanningPayload;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

/** `GET /api/planning` : de quoi composer un plan hors réseau (Kadens Plan). */
final class PlanningController extends AbstractController
{
    /** `athlete` : le passé et les objectifs de cet athlète, à la place des siens. */
    #[Route('/api/planning', name: 'api_planning', methods: ['GET'])]
    public function show(PlanningPayload $payload, UserRepository $users, CoachingResolver $coaching, #[MapQueryParameter] ?int $athlete = null): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        $subject = null === $athlete ? $user : $users->find($athlete);
        if (null === $subject || ($subject !== $user && !$coaching->isAcceptedCoachOf($user, $subject))) {
            throw $this->createNotFoundException('Athlète introuvable.');
        }

        return ApiJson::response($payload->build($user, $subject));
    }

    /** Crée le lien d'abonnement à l'agenda, ou le remplace : l'ancien ne marche plus. */
    #[Route('/api/calendar/feed', name: 'api_calendar_feed', methods: ['POST'])]
    public function feed(PlanningPayload $payload, EntityManagerInterface $em): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $user->setCalendarFeedToken(bin2hex(random_bytes(32)));
        $em->flush();

        return ApiJson::response(['feedUrl' => $payload->feedUrl($user)]);
    }
}
