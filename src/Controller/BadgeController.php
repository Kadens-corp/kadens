<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Http\LocalPath;
use App\Service\Badge\BadgeCelebrations;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Le geste « Continuer » de l'écran de déblocage (#145) : ce qui vient d'être
 * montré ne revient plus, ni ici ni sur le téléphone. Un formulaire posté et
 * une redirection vers la page d'où l'on vient, sans JS requis.
 */
final class BadgeController extends AbstractController
{
    #[Route('/badges/celebrated', name: 'app_badges_celebrated', methods: ['POST'])]
    public function celebrated(Request $request, BadgeCelebrations $celebrations): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $payload = $request->getPayload();

        if (!$this->isCsrfTokenValid('badges_celebrated', $payload->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $celebrations->markCelebrated($user, self::ids($payload->all('awards')), self::ids($payload->all('reigns')));

        return $this->redirect(LocalPath::orRoot($payload->getString('_back')));
    }

    /**
     * @param array<mixed> $raw
     *
     * @return list<int>
     */
    private static function ids(array $raw): array
    {
        return array_values(array_unique(array_map('intval', array_filter($raw, 'is_numeric'))));
    }
}
