<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La politique de confidentialité du site, de l'app Android et de l'app montre.
 *
 * **Anonyme**, comme `/app` : le Connect IQ Store de Garmin exige un lien que
 * n'importe qui peut ouvrir, avant même d'avoir un compte.
 *
 * Elle décrit ce que le code fait **vraiment**. Une donnée personnelle de plus en
 * base, un service tiers appelé ou un nouveau partage : la page change dans le
 * même commit.
 */
final class PrivacyController extends AbstractController
{
    #[Route('/confidentialite', name: 'app_privacy', methods: ['GET'])]
    public function __invoke(#[Autowire('%app.contact_email%')] string $contactEmail): Response
    {
        return $this->render('app/privacy.html.twig', [
            'contactEmail' => $contactEmail,
        ]);
    }
}
