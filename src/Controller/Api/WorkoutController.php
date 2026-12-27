<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\ScheduledStatus;
use App\Http\ApiJson;
use App\Http\ApiProblem;
use App\Http\Planning\CalendarInput;
use App\Http\Planning\GiveInput;
use App\Http\Planning\SessionEnvelope;
use App\Http\XlsxResponse;
use App\Repository\UserRepository;
use App\Repository\WorkoutRepository;
use App\Security\Voter\WorkoutVoter;
use App\Service\CoachingResolver;
use App\Service\ExcelExporter;
use App\Service\Planning\CannotWriteException;
use App\Service\Planning\PlanDocument;
use App\Service\Planning\Revision;
use App\Service\Planning\WorkoutWriter;
use App\Service\SharedWorkoutCopier;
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
 * Les séances de la bibliothèque, pour Kadens Plan. Mêmes règles que les plans
 * (`PlanController`). La copie que porte une case n'existe pas ici : elle s'écrit
 * avec son plan.
 */
#[Route('/api/workouts/{uuid}', requirements: ['uuid' => Requirement::UUID])]
final class WorkoutController extends AbstractController
{
    public function __construct(
        private readonly WorkoutRepository $workouts,
        private readonly PlanDocument $documents,
        private readonly CoachingResolver $coaching,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'api_workout_show', methods: ['GET'])]
    public function show(Uuid $uuid): JsonResponse
    {
        return $this->document($this->authorized($uuid, WorkoutVoter::VIEW));
    }

    #[Route('', name: 'api_workout_put', methods: ['PUT'])]
    public function put(Uuid $uuid, #[MapRequestPayload] SessionEnvelope $envelope, WorkoutWriter $writer, UserRepository $users): Response
    {
        $input = $envelope->session ?? throw new \LogicException('Garanti par la validation.');
        $user = $this->currentUser();
        if (!$input->uuid()->equals($uuid)) {
            return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, 'L\'identifiant de la séance ne correspond pas à l\'adresse.');
        }

        $workout = $this->workouts->findOneBy(['uuid' => $uuid]);
        if (null === $workout) {
            if (null !== $envelope->baseRevision) {
                throw $this->createNotFoundException('Cette séance a été supprimée.');
            }
            $owner = null === $envelope->athlete ? $user : $users->find($envelope->athlete);
            if (null === $owner || ($owner !== $user && !$this->coaching->isAcceptedCoachOf($user, $owner))) {
                return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, 'Tu ne suis pas cet athlète.');
            }
            $workout = (new Workout())->setUuid($uuid)->setOwner($owner);
        } else {
            $workout = $this->authorized($uuid, WorkoutVoter::EDIT);
            $current = $this->documents->saved($workout, $user)['revision'];
            if ($current === Revision::of($input)) {
                return $this->document($workout);
            }
            if ($current !== $envelope->baseRevision) {
                return ApiProblem::response(Response::HTTP_CONFLICT, 'Cette séance a changé sur le site.');
            }
        }

        try {
            $writer->write($workout, $input, $writer->exercisesOf([$input]), $user);
        } catch (CannotWriteException $refused) {
            return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, $refused->getMessage());
        }
        $this->em->persist($workout);
        $this->em->flush();

        return $this->document($workout);
    }

    /** Les plans qui l'utilisent gardent leur copie, les séances déjà faites leur réalisé. */
    #[Route('', name: 'api_workout_delete', methods: ['DELETE'])]
    public function delete(Uuid $uuid): Response
    {
        $this->em->remove($this->authorized($uuid, WorkoutVoter::DELETE));
        $this->em->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Une séance seule à une date, sans plan. */
    #[Route('/calendar', name: 'api_workout_schedule', methods: ['POST'])]
    public function schedule(Uuid $uuid, #[MapRequestPayload] CalendarInput $input): Response
    {
        $workout = $this->authorized($uuid, WorkoutVoter::EDIT);
        if (null === $input->date) {
            return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, 'Il manque la date.');
        }
        $date = new \DateTimeImmutable($input->date);

        $this->em->persist((new ScheduledWorkout())
            ->setOwner($workout->getOwner() ?? $this->currentUser())
            ->setWorkout($workout)
            ->setScheduledDate($date)
            // Le coach programme, il ne note pas à la place de l'athlète. Et on ne
            // peut pas avoir déjà fait une séance à venir.
            ->setStatus($input->done && $workout->getOwner() === $this->currentUser() && $date <= new \DateTimeImmutable('today') ? ScheduledStatus::DONE : ScheduledStatus::PLANNED));
        $this->em->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/share', name: 'api_workout_share', methods: ['POST'])]
    public function share(Uuid $uuid, ShareLink $link): JsonResponse
    {
        $workout = $this->ownerOnly($this->authorized($uuid, WorkoutVoter::EDIT));
        $link->open($workout);
        $this->em->flush();

        return $this->document($workout);
    }

    #[Route('/share', name: 'api_workout_unshare', methods: ['DELETE'])]
    public function unshare(Uuid $uuid, ShareLink $link): JsonResponse
    {
        $workout = $this->ownerOnly($this->authorized($uuid, WorkoutVoter::EDIT));
        $link->close($workout);
        $this->em->flush();

        return $this->document($workout);
    }

    #[Route('/give', name: 'api_workout_give', methods: ['POST'])]
    public function give(Uuid $uuid, #[MapRequestPayload] GiveInput $input, UserRepository $users, SharedWorkoutCopier $copier): Response
    {
        $workout = $this->ownerOnly($this->authorized($uuid, WorkoutVoter::EDIT));
        $athlete = $users->find($input->athlete ?? 0);
        if (null === $athlete || !$this->coaching->isAcceptedCoachOf($this->currentUser(), $athlete)) {
            return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, 'Choisis un de tes athlètes.');
        }
        $copier->copyFor($workout, $athlete);
        $this->em->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/export', name: 'api_workout_export', methods: ['GET'])]
    public function export(Uuid $uuid, ExcelExporter $exporter): Response
    {
        return XlsxResponse::of($exporter->workout($this->authorized($uuid, WorkoutVoter::VIEW)), 'kadens-seance.xlsx');
    }

    private function document(Workout $workout): JsonResponse
    {
        return ApiJson::response($this->documents->saved($workout, $this->currentUser()));
    }

    private function authorized(Uuid $uuid, string $attribute): Workout
    {
        $workout = $this->workouts->findOneBy(['uuid' => $uuid, 'planLocal' => false]) ?? throw $this->createNotFoundException('Séance introuvable.');
        $this->denyAccessUnlessGranted($attribute, $workout);

        return $workout;
    }

    private function ownerOnly(Workout $workout): Workout
    {
        if ($workout->getOwner() !== $this->currentUser()) {
            throw $this->createAccessDeniedException('Seul le propriétaire de la séance peut le faire.');
        }

        return $workout;
    }

    private function currentUser(): User
    {
        /** @var User $user */
        $user = $this->getUser();

        return $user;
    }
}
