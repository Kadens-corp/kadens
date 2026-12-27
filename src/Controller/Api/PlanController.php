<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\PlanTemplate;
use App\Entity\User;
use App\Http\ApiJson;
use App\Http\ApiProblem;
use App\Http\Planning\CalendarInput;
use App\Http\Planning\GiveInput;
use App\Http\Planning\PlanEnvelope;
use App\Http\XlsxResponse;
use App\Repository\PlanTemplateRepository;
use App\Repository\ScheduledWorkoutRepository;
use App\Repository\UserRepository;
use App\Security\Voter\PlanTemplateVoter;
use App\Service\CoachingResolver;
use App\Service\ExcelExporter;
use App\Service\Planning\CannotWriteException;
use App\Service\Planning\PlanDocument;
use App\Service\Planning\PlanWriter;
use App\Service\Planning\Revision;
use App\Service\PlanScheduler;
use App\Service\PlanTransfer;
use App\Service\SharedPlanCopier;
use App\Service\ShareLink;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * Les plans, pour Kadens Plan. Un plan se lit et s'écrit **entier** : le téléphone
 * l'édite hors réseau, et n'a pas de suite de gestes à rejouer.
 *
 * Le coach lit, écrit et place le plan de son athlète, dans l'agenda de l'athlète.
 * Le partager ou le donner reste au propriétaire.
 */
#[Route('/api/plans/{uuid}', requirements: ['uuid' => Requirement::UUID])]
final class PlanController extends AbstractController
{
    public function __construct(
        private readonly PlanTemplateRepository $plans,
        private readonly PlanDocument $documents,
        private readonly CoachingResolver $coaching,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'api_plan_show', methods: ['GET'])]
    public function show(Uuid $uuid): JsonResponse
    {
        return $this->document($this->authorized($uuid, PlanTemplateVoter::VIEW));
    }

    /**
     * Crée ou remplace. Un plan changé sur le site depuis `baseRevision` n'est pas
     * écrasé : 409, au téléphone de demander quoi garder.
     */
    #[Route('', name: 'api_plan_put', methods: ['PUT'])]
    public function put(Uuid $uuid, #[MapRequestPayload] PlanEnvelope $envelope, PlanWriter $writer, UserRepository $users): Response
    {
        $input = $envelope->plan ?? throw new \LogicException('Garanti par la validation.');
        $user = $this->currentUser();
        $plan = $this->plans->findByUuidWithContent($uuid);

        if (null === $plan) {
            if (null !== $envelope->baseRevision) {
                throw $this->createNotFoundException('Ce plan a été supprimé.');
            }
            $owner = null === $input->athlete ? $user : $users->find($input->athlete);
            if (null === $owner || ($owner !== $user && !$this->coaching->isAcceptedCoachOf($user, $owner))) {
                return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, 'Tu ne suis pas cet athlète.');
            }
            $plan = (new PlanTemplate())->setUuid($uuid)->setOwner($owner);
        } else {
            $this->denyAccessUnlessGranted(PlanTemplateVoter::EDIT, $plan);
            $current = Revision::of($this->documents->content($plan, $user));
            if ($current === Revision::of($input)) {
                return $this->document($plan);
            }
            if ($current !== $envelope->baseRevision) {
                return ApiProblem::response(Response::HTTP_CONFLICT, 'Ce plan a changé sur le site.');
            }
        }

        try {
            $writer->write($plan, $input, $user);
        } catch (CannotWriteException $refused) {
            return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, $refused->getMessage());
        }

        return $this->document($plan);
    }

    #[Route('', name: 'api_plan_delete', methods: ['DELETE'])]
    public function delete(Uuid $uuid): Response
    {
        $plan = $this->authorized($uuid, PlanTemplateVoter::DELETE);
        $this->em->remove($plan);
        $this->em->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Déjà posé, le plan garde ses dates et ne reçoit que ses nouvelles séances. */
    #[Route('/calendar', name: 'api_plan_schedule', methods: ['POST'])]
    public function schedule(Uuid $uuid, #[MapRequestPayload] CalendarInput $input, PlanScheduler $scheduler): Response
    {
        $plan = $this->authorized($uuid, PlanTemplateVoter::EDIT);
        if (null === $input->startsOn) {
            return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, 'Il manque la date de départ.');
        }
        $scheduler->instantiate($plan, $plan->getOwner() ?? $this->currentUser(), new \DateTimeImmutable($input->startsOn));

        return $this->document($plan);
    }

    #[Route('/calendar', name: 'api_plan_unschedule', methods: ['DELETE'])]
    public function unschedule(Uuid $uuid, ScheduledWorkoutRepository $scheduled): JsonResponse
    {
        $plan = $this->authorized($uuid, PlanTemplateVoter::EDIT);
        // Le réalisé part avec la séance datée : seul celui qui l'a fait en décide.
        $this->ownerOnly($plan);
        foreach ($scheduled->findBySourcePlanTemplateForOwner($plan, $this->currentUser()) as $one) {
            $this->em->remove($one);
        }
        $this->em->flush();

        return $this->document($plan);
    }

    #[Route('/share', name: 'api_plan_share', methods: ['POST'])]
    public function share(Uuid $uuid, ShareLink $link): JsonResponse
    {
        $plan = $this->ownerOnly($this->authorized($uuid, PlanTemplateVoter::EDIT));
        $link->open($plan);
        $this->em->flush();

        return $this->document($plan);
    }

    #[Route('/share', name: 'api_plan_unshare', methods: ['DELETE'])]
    public function unshare(Uuid $uuid, ShareLink $link): JsonResponse
    {
        $plan = $this->ownerOnly($this->authorized($uuid, PlanTemplateVoter::EDIT));
        $link->close($plan);
        $this->em->flush();

        return $this->document($plan);
    }

    /** Une copie à l'athlète, ou le plan lui-même, qui change alors de propriétaire. */
    #[Route('/give', name: 'api_plan_give', methods: ['POST'])]
    public function give(Uuid $uuid, #[MapRequestPayload] GiveInput $input, UserRepository $users, SharedPlanCopier $copier, PlanTransfer $transfer): Response
    {
        $plan = $this->ownerOnly($this->authorized($uuid, PlanTemplateVoter::EDIT));
        $athlete = $users->find($input->athlete ?? 0);
        if (null === $athlete || !$this->coaching->isAcceptedCoachOf($this->currentUser(), $athlete)) {
            return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, 'Choisis un de tes athlètes.');
        }

        if ($input->keep) {
            $copier->copyFor($plan, $athlete);
        } elseif (!$plan->getScheduledWorkouts()->isEmpty()) {
            return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, 'Ce plan est déjà à ton calendrier : donne plutôt une copie.');
        } else {
            $transfer->transfer($plan, $athlete);
        }
        $this->em->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/export', name: 'api_plan_export', methods: ['GET'])]
    public function export(Uuid $uuid, ExcelExporter $exporter): Response
    {
        $plan = $this->authorized($uuid, PlanTemplateVoter::VIEW);

        return XlsxResponse::of($exporter->planTemplate($plan), 'kadens-plan.xlsx');
    }

    private function document(PlanTemplate $plan): JsonResponse
    {
        return ApiJson::response($this->documents->plan($plan, $this->currentUser()));
    }

    private function authorized(Uuid $uuid, string $attribute): PlanTemplate
    {
        $plan = $this->plans->findByUuidWithContent($uuid) ?? throw $this->createNotFoundException('Plan introuvable.');
        $this->denyAccessUnlessGranted($attribute, $plan);

        return $plan;
    }

    private function ownerOnly(PlanTemplate $plan): PlanTemplate
    {
        if ($plan->getOwner() !== $this->currentUser()) {
            throw $this->createAccessDeniedException('Seul le propriétaire du plan peut le faire.');
        }

        return $plan;
    }

    private function currentUser(): User
    {
        /** @var User $user */
        $user = $this->getUser();

        return $user;
    }
}
