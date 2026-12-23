<?php

namespace App\Controller;

use App\Entity\ApiToken;
use App\Entity\PairingCode;
use App\Entity\User;
use App\Form\ChangePasswordType;
use App\Form\DisplaySettingsType;
use App\Enum\MuscleGroup;
use App\Enum\ProfileTab;
use App\Enum\StatsRange;
use App\Enum\StatsTab;
use App\Form\ProfileType;
use App\Form\UsernameType;
use App\Http\LocalPath;
use App\Repository\ApiTokenRepository;
use App\Repository\ImportedActivityRepository;
use App\Repository\IntervalsConnectionRepository;
use App\Repository\PairingCodeRepository;
use App\Service\Badge\BadgeShelf;
use App\Service\HeartRateZones;
use App\Service\PairingQr;
use App\Service\ProfileStats;
use App\Service\StatsPeriod;
use App\Service\TrainingHistory;
use App\Service\TrainingLog;
use App\Service\TrainingStats;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\UX\Turbo\TurboBundle;

/**
 * Page profil : l'identité de l'athlète en tête (vitals, records clés), puis
 * trois onglets (cf. ProfileTab) — aperçu, fiche complète, stats depuis le
 * début. Combine les stats générales (ProfileStats) et la fiche éditable
 * (ProfileType). L'accueil (« / ») est à part, dans HomeController.
 */
final class ProfileController extends AbstractController
{
    /**
     * Injecté au constructeur et non par action : trois points de rendu de
     * `/profile/settings` doivent servir la liste des appareils (l'affichage, le
     * repli sans JS de l'émission d'un code, et les deux révocations), et une
     * page qui oublierait de la passer casserait en `strict_variables`.
     */
    public function __construct(
        private readonly ApiTokenRepository $apiTokens,
        private readonly IntervalsConnectionRepository $intervalsConnections,
        private readonly ImportedActivityRepository $importedActivities,
    ) {
    }

    /**
     * L'onglet est un paramètre d'URL (`?tab=`), la page se rend entièrement :
     * même règle que `/profile/stats`, un lien par onglet et aucun fragment.
     */
    #[Route('/profile', name: 'app_profile', methods: ['GET'])]
    public function index(
        Request $request,
        ProfileStats $profileStats,
        HeartRateZones $heartRateZones,
        BadgeShelf $badges,
    ): Response {
        /** @var User $user */
        $user = $this->getUser();

        // #145 — badges éteints (pas de lancement) : pas d'onglet.
        $tabs = $badges->isEnabled()
            ? ProfileTab::cases()
            : array_filter(ProfileTab::cases(), static fn (ProfileTab $t): bool => ProfileTab::BADGES !== $t);
        $tab = ProfileTab::resolve($request->query->getString('tab'));
        $tab = \in_array($tab, $tabs, true) ? $tab : ProfileTab::OVERVIEW;

        return $this->render('profile/index.html.twig', [
            'stats' => $profileStats->for($user),
            'hrZones' => $heartRateZones->forUser($user),
            'tab' => $tab,
            'tabs' => $tabs,
            'badges' => ProfileTab::BADGES === $tab ? $badges->for($user) : null,
        ]);
    }

    /**
     * Statistiques détaillées, sur une fenêtre de temps choisie.
     *
     * **La fenêtre est un paramètre d'URL, et la page se rend entièrement.** Pas
     * de fragment rechargé : la page de consultation reste auto-suffisante (la
     * condition du cache offline), fonctionne sans JS, et chaque fenêtre a son
     * lien — « mes stats de juillet » se partage et se met en favori. Turbo
     * Drive fait la transition sans clignotement, il n'y a rien à câbler pour ça.
     *
     * La valeur brute n'est jamais validée ici : StatsPeriod la lit et retombe
     * sur la fenêtre par défaut si elle ne veut rien dire. Un lien périmé doit
     * afficher des statistiques, pas une 404.
     *
     * La rubrique (`?tab=`, cf. StatsTab) suit la même règle : un lien par
     * onglet, pas de bascule côté client, pour que changer de fenêtre garde
     * l'onglet ouvert et inversement.
     */
    #[Route('/profile/stats', name: 'app_profile_stats', methods: ['GET'])]
    public function stats(Request $request, TrainingStats $training): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $period = StatsPeriod::resolve($request->query->getString('range'));

        return $this->render('profile/stats.html.twig', [
            'stats' => $training->over($user, $period),
            'period' => $period,
            'ranges' => StatsRange::pickable(),
            'months' => $training->availableMonths($user),
            'years' => $training->availableYears($user),
            'tab' => StatsTab::resolve($request->query->getString('tab')),
            'tabs' => StatsTab::cases(),
        ]);
    }

    /**
     * Le journal du réalisé : les séances consignées d'une fenêtre, la plus
     * récente d'abord, chacune résumée en une ligne cliquable.
     *
     * Il répond à une question que ni les statistiques ni l'historique ne
     * posaient. `/profile/stats` agrège (« combien de tonnage sur six mois »),
     * `/profile/history` situe dans le temps (un calendrier, sans chiffres) ;
     * ici on PARCOURT les séances une à une, avec ce que chacune a pesé.
     *
     * Même fenêtre et même sélecteur que les statistiques (`StatsPeriod`) : il
     * n'y a qu'une façon de dire « quatre semaines » dans l'app, et passer d'une
     * page à l'autre garde la fenêtre courante.
     */
    #[Route('/profile/log', name: 'app_profile_log', methods: ['GET'])]
    public function log(Request $request, TrainingLog $log, TrainingStats $training): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $period = StatsPeriod::resolve($request->query->getString('range'));

        $groups = $log->monthly($user, $period);

        return $this->render('profile/log.html.twig', [
            'groups' => $groups,
            'sessions' => array_sum(array_column($groups, 'sessions')),
            'total' => $log->total($user),
            'unloggedStrength' => $log->unloggedStrength($user, $period),
            'period' => $period,
            'ranges' => StatsRange::pickable(),
            'months' => $training->availableMonths($user),
            'years' => $training->availableYears($user),
        ]);
    }

    /**
     * L'historique en calendrier : tous les mois, du plus récent au plus ancien.
     *
     * **Aucun paramètre d'URL, et c'est le point.** `/profile/stats` répond
     * toujours d'une fenêtre choisie ; ici la réponse EST l'étendue complète.
     * Accepter un `?range=` obligerait à choisir ce qu'on cherche justement à
     * embrasser d'un seul regard — un `?range=` traînant dans un lien est donc
     * simplement ignoré, pas rejeté. Seul `?from=` est lu, par le lien de
     * retour du template (ouverture depuis le calendrier) : il ne change rien
     * au contenu.
     *
     * La page se rend entièrement côté serveur, sans fragment ni chargement
     * différé : elle reste auto-suffisante (condition du cache offline) et
     * lisible sans JS, comme le reste des vues de consultation.
     */
    #[Route('/profile/history', name: 'app_profile_history', methods: ['GET'])]
    public function history(TrainingHistory $history): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->render('profile/history.html.twig', [
            'history' => $history->calendar($user),
            'groups' => MuscleGroup::cases(),
        ]);
    }

    /**
     * Édition de la fiche athlète. Sous `^/profile` (protégé par access_control).
     */
    #[Route('/profile/edit', name: 'app_profile_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, EntityManagerInterface $entityManager): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $form = $this->createForm(ProfileType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();
            $this->addFlash('success', 'Fiche athlète mise à jour.');

            return $this->redirectToRoute('app_profile', ['tab' => ProfileTab::SHEET->value]);
        }

        return $this->render('profile/edit.html.twig', [
            'form' => $form,
        ]);
    }

    /**
     * Paramètres du compte : identifiants et sécurité (le contenu sportif reste
     * sur la fiche athlète). Sous `^/profile`, donc protégé par access_control.
     */
    #[Route('/profile/settings', name: 'app_profile_settings', methods: ['GET', 'POST'])]
    public function settings(
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
        Security $security,
    ): Response {
        /** @var User $user */
        $user = $this->getUser();

        // Trois formulaires sur une même route : chacun ne lit la requête que si
        // c'est LUI qui a été posté. Un `handleRequest()` inconditionnel sur tous
        // ferait valider les autres à vide au premier envoi de l'un — pour
        // `display_settings`, mappé sur `User`, ça écraserait la préférence avec
        // la valeur par défaut de l'enum ; pour `username`, ça effacerait le pseudo.
        $usernameForm = $this->createForm(UsernameType::class, $user);
        $display = $this->createForm(DisplaySettingsType::class, $user);
        $form = $this->createForm(ChangePasswordType::class);

        $posted = $request->request->keys();

        if (\in_array($usernameForm->getName(), $posted, true)) {
            $usernameForm->handleRequest($request);

            if ($usernameForm->isSubmitted() && $usernameForm->isValid()) {
                // Passer par ici vaut réponse à l'invitation, même pour vider le
                // champ : retirer son pseudo est un choix, pas un oubli à relancer.
                $user->setUsernamePromptDismissedAt($user->getUsernamePromptDismissedAt() ?? new \DateTimeImmutable());
                $entityManager->flush();

                $this->addFlash('success', null === $user->getUsername() ? 'Pseudo retiré.' : 'Pseudo mis à jour.');

                return $this->redirectToRoute('app_profile_settings');
            }

            $this->discardRejectedUsername($usernameForm, $entityManager, $user);
        }

        if (\in_array($display->getName(), $posted, true)) {
            $display->handleRequest($request);

            if ($display->isSubmitted() && $display->isValid()) {
                $entityManager->flush();

                $this->addFlash('success', 'Préférences d\'affichage mises à jour.');

                return $this->redirectToRoute('app_profile_settings');
            }
        }

        if (\in_array($form->getName(), $posted, true)) {
            $form->handleRequest($request);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = (string) $form->get('plainPassword')->getData();

            // Refus du « changement » qui n'en est pas un : sans ça, le
            // formulaire répondrait « mot de passe mis à jour » sans rien changer.
            if ($passwordHasher->isPasswordValid($user, $plainPassword)) {
                $form->get('plainPassword')->addError(
                    new FormError('Le nouveau mot de passe doit être différent de l\'actuel.')
                );
            } else {
                $user->setPassword($passwordHasher->hashPassword($user, $plainPassword));
                $entityManager->flush();

                // Le hash fait partie du token stocké en session : sans
                // ré-authentification, la requête suivante verrait un utilisateur
                // « changé » et déconnecterait l'auteur du changement.
                $security->login($user);

                $this->addFlash('success', 'Mot de passe mis à jour.');

                return $this->redirectToRoute('app_profile_settings');
            }
        }

        return $this->render('profile/settings.html.twig', [
            'usernameForm' => $usernameForm,
            'form' => $form,
            'display' => $display,
            'devices' => $this->apiTokens->findForOwner($user),
        ] + $this->intervalsContext($user));
    }

    /**
     * Réponse à l'invitation à choisir un pseudo (`components/_username_prompt`),
     * qui s'ouvre sur n'importe quelle page tant qu'il n'y en a pas. Retour à la
     * page d'où l'on vient (`_back`), sinon l'invitation ferait perdre sa place.
     *
     * Le refus (pseudo pris, invalide) ne peut pas se rendre sur la page
     * d'origine, que ce contrôleur ne sait pas construire : il se rend ici, sur
     * une page qui ne porte que ce formulaire. C'est aussi le repli sans JS, et
     * ce que sert le GET.
     */
    #[Route('/profile/username', name: 'app_profile_username', methods: ['GET', 'POST'])]
    public function username(Request $request, EntityManagerInterface $entityManager): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $form = $this->createForm(UsernameType::class, $user, ['required' => true]);
        $form->handleRequest($request);

        $back = LocalPath::orRoot($request->request->getString('_back', $request->query->getString('back')));

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', sprintf('C\'est noté, tu t\'appelles maintenant %s.', $user->getDisplayName()));

            return $this->redirect($back);
        }

        $this->discardRejectedUsername($form, $entityManager, $user);

        return $this->render('profile/username.html.twig', [
            'form' => $form,
            'back' => $back,
        ]);
    }

    /**
     * « Non merci » : l'invitation ne revient plus, sur aucun appareil. Le pseudo
     * reste ajoutable depuis les paramètres.
     */
    #[Route('/profile/username/dismiss', name: 'app_profile_username_dismiss', methods: ['POST'])]
    public function dismissUsernamePrompt(Request $request, EntityManagerInterface $entityManager): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('username_dismiss', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $user->setUsernamePromptDismissedAt($user->getUsernamePromptDismissedAt() ?? new \DateTimeImmutable());
        $entityManager->flush();

        return $this->redirect(LocalPath::orRoot($request->getPayload()->getString('_back')));
    }

    /**
     * Émet un code d'appairage et rend le panneau qui l'affiche (§0.6, KL-47).
     * C'est le seul chemin qui en crée : un code est **lié à la session desktop
     * qui l'a produit**, donc à un utilisateur déjà authentifié — c'est ce qui
     * interdit de s'appairer au compte d'un autre.
     *
     * Sous le pare-feu `main`, et hors `^/profile` : `security.yaml` couvre
     * `^/pairing` explicitement. Le CSRF est vérifié à la main comme partout
     * ailleurs dans le projet, la requête ne passant pas par un `FormType`.
     *
     * **Une écriture, donc un POST — et pas de redirection après.** Le code en
     * clair n'existe que dans la réponse qui l'émet et sur l'écran qui l'affiche
     * (la base n'en a que l'empreinte) : rediriger obligerait à le faire vivre
     * ailleurs, en session, c'est-à-dire à créer un second endroit où un secret
     * de deux minutes traîne. Le repli sans JS rend donc la page entière en
     * réponse au POST ; avec Turbo, seul le panneau est remplacé.
     */
    #[Route('/pairing/code', name: 'app_pairing_code', methods: ['POST'])]
    public function pairingCode(
        Request $request,
        PairingCodeRepository $pairingCodes,
        EntityManagerInterface $entityManager,
        PairingQr $pairingQr,
    ): Response {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('pairing_code', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        // Un écran, un code : régénérer invalide le précédent, qui resterait
        // sinon échangeable deux minutes sur un poste qu'on vient de quitter.
        $pairingCodes->deleteUnusedFor($user);

        $code = PairingCode::generateCode();
        $pairingCode = new PairingCode($user, $code);

        $entityManager->persist($pairingCode);
        $entityManager->flush();

        $payload = $pairingQr->payload(
            $pairingCode,
            $code,
            $request->getSchemeAndHttpHost().$request->getBaseUrl(),
        );

        $context = [
            'pairing' => $pairingCode,
            'pairingCode' => $code,
            'pairingQr' => $pairingQr->svg($payload),
        ];

        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('profile/stream/pairing.stream.html.twig', $context);
        }

        return $this->render('profile/settings.html.twig', $context + [
            'usernameForm' => $this->createForm(UsernameType::class, $user)->createView(),
            'form' => $this->createForm(ChangePasswordType::class)->createView(),
            'display' => $this->createForm(DisplaySettingsType::class, $user)->createView(),
            'devices' => $this->apiTokens->findForOwner($user),
        ] + $this->intervalsContext($user));
    }

    /**
     * L'état d'un code émis, pour la confirmation visuelle du desktop : « ce
     * téléphone-là vient de se connecter ». C'est ce que le snapshot
     * `consumedByDevice` de KL-46 existait pour permettre.
     *
     * Interrogée en boucle par le contrôleur Stimulus `pairing`, mais **bornée
     * par nature** : elle n'a plus rien à dire dès que le code est consommé ou
     * échu, et la fenêtre entière dure deux minutes. Ce n'est donc pas l'AJAX
     * post-chargement que le projet refuse sur ses pages de consultation — il
     * n'y a rien à mettre en cache offline dans un secret qui périme.
     *
     * La garde est le propriétaire, et un code qui n'est pas le sien rend
     * **404** : un 403 confirmerait qu'il existe.
     */
    #[Route('/pairing/{id}/status', name: 'app_pairing_status', methods: ['GET'])]
    public function pairingStatus(PairingCode $pairingCode): JsonResponse
    {
        if ($pairingCode->getOwner() !== $this->getUser()) {
            throw $this->createNotFoundException();
        }

        return $this->json([
            'used' => $pairingCode->isUsed(),
            // Le nom vient du téléphone : il est rendu tel quel dans du texte,
            // jamais dans du HTML assemblé côté client.
            'device' => $pairingCode->getConsumedByDevice(),
            'expired' => $pairingCode->isExpired(),
        ]);
    }

    /**
     * Révoque un appareil (KL-12). Sans ce geste, l'appairage n'est pas
     * réversible : un jeton dont l'échéance glisse à chaque usage ne s'éteint
     * jamais tout seul tant que le téléphone qui le porte s'en sert.
     *
     * **Révoquer, c'est supprimer la ligne**, comme `POST /api/auth/logout`
     * (KL-11). Un jeton qu'on marquerait « révoqué » demanderait à toutes les
     * lectures de s'en souvenir ; l'absence, elle, ne s'oublie pas.
     *
     * Un jeton qui n'est pas le sien rend **404 et non 403** : même raisonnement
     * que l'état d'un code d'appairage — distinguer « pas à toi » de « n'existe
     * pas » confirmerait l'existence à qui essaie des identifiants.
     */
    #[Route('/profile/devices/{id}/revoke', name: 'app_profile_device_revoke', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function revokeDevice(
        Request $request,
        ApiToken $apiToken,
        EntityManagerInterface $entityManager,
    ): Response {
        /** @var User $user */
        $user = $this->getUser();

        if ($apiToken->getOwner() !== $user) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('revoke_device'.$apiToken->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $entityManager->remove($apiToken);
        $entityManager->flush();

        return $this->afterRevocation($request, $user, 'Appareil révoqué.');
    }

    /**
     * « Tout révoquer » : le geste qu'on fait quand on ne sait plus ce qui est
     * connecté. Il ne touche **que les jetons**, pas les codes d'appairage non
     * consommés : un code n'est pas un accès mais une invitation de deux minutes,
     * affichée sur l'écran de celui-là même qui révoque — il ne peut pas être
     * parti avec le téléphone perdu.
     */
    #[Route('/profile/devices/revoke-all', name: 'app_profile_devices_revoke_all', methods: ['POST'])]
    public function revokeAllDevices(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('revoke_devices', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $this->apiTokens->deleteForOwner($user);

        return $this->afterRevocation($request, $user, 'Tous les appareils ont été révoqués.');
    }

    /**
     * Le formulaire du pseudo est mappé sur `User`, qui est aussi `app.user` : un
     * pseudo refusé (déjà pris) resterait sinon dans l'entité le temps du rendu,
     * et l'en-tête l'afficherait comme accepté. On relit le compte en base ; le
     * champ, lui, garde la saisie et son erreur (un formulaire soumis se rend
     * depuis ce qui a été envoyé, pas depuis l'entité).
     *
     * @param FormInterface<User> $form
     */
    private function discardRejectedUsername(FormInterface $form, EntityManagerInterface $entityManager, User $user): void
    {
        if ($form->isSubmitted() && !$form->isValid()) {
            $entityManager->refresh($user);
        }
    }

    /**
     * Ce que la carte Intervals.icu de `/profile/settings` affiche. Même raison
     * que la liste des appareils : deux points de rendu servent la page, un
     * oubli casserait en `strict_variables`.
     *
     * @return array{intervalsConnection: ?\App\Entity\IntervalsConnection, unattachedActivities: int}
     */
    private function intervalsContext(User $user): array
    {
        return [
            'intervalsConnection' => $this->intervalsConnections->findForOwner($user),
            'unattachedActivities' => $this->importedActivities->countUnattachedForOwner($user),
        ];
    }

    /**
     * La réponse commune aux deux révocations : le panneau des appareils, re-rendu
     * en place. Repli sans JS = redirection avec un message.
     *
     * Un stream **plutôt qu'une redirection systématique** pour la même raison
     * qu'en KL-47 : la page porte trois choses indépendantes (un QR affiché, une
     * saisie de mot de passe, cette liste), et révoquer un vieil appareil pendant
     * qu'on en appaire un nouveau est un geste normal — il n'a pas à effacer le
     * code à l'écran.
     *
     * **Pas de flash dans la branche stream** : il n'y a pas de rechargement pour
     * l'afficher, il resterait en session et surgirait à la navigation suivante.
     * La ligne qui disparaît est la confirmation.
     */
    private function afterRevocation(Request $request, User $user, string $message): Response
    {
        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('profile/stream/devices.stream.html.twig', [
                'devices' => $this->apiTokens->findForOwner($user),
            ]);
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('app_profile_settings');
    }
}
