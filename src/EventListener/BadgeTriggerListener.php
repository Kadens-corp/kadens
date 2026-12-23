<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Goal;
use App\Entity\ImportedActivity;
use App\Entity\LeagueMembership;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Service\Badge\BadgeRefresh;
use App\Service\Badge\BadgeTriggers;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Le déclencheur des badges (#145) : **le serveur décide, seul**, et il n'y a
 * qu'une porte d'entrée, quel que soit le chemin de l'écriture.
 *
 * 1. Au flush, on note le propriétaire de tout ce qui peut faire gagner ou
 *    perdre un badge : séance datée et son réalisé (fin de séance web ou
 *    mobile, statut coché, suppression), sortie importée (cron Intervals,
 *    synchro à la main), objectif, copie d'une séance d'ami, ligue, profil
 *    (poids, date de naissance).
 * 2. Avant d'envoyer la réponse (ou à la fin d'une commande), on recalcule ces
 *    comptes. Avant et pas après : la page suivante, souvent une redirection,
 *    doit déjà montrer l'écran de déblocage.
 *
 * Un badge ne fait jamais échouer une requête : une erreur de calcul se
 * journalise, la séance reste enregistrée, le cron quotidien rattrapera.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsEventListener(event: KernelEvents::RESPONSE, method: 'onResponse', priority: -100)]
#[AsEventListener(event: ConsoleEvents::TERMINATE, method: 'onConsoleTerminate')]
final class BadgeTriggerListener
{
    private bool $refreshing = false;

    public function __construct(
        private readonly BadgeTriggers $triggers,
        private readonly BadgeRefresh $refresh,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if ($this->refreshing) {
            return;
        }

        $uow = $args->getObjectManager()->getUnitOfWork();

        foreach ([
            $uow->getScheduledEntityInsertions(),
            $uow->getScheduledEntityUpdates(),
            $uow->getScheduledEntityDeletions(),
        ] as $entities) {
            foreach ($entities as $entity) {
                $this->triggers->touch(self::ownerOf($entity));
            }
        }

        foreach ($uow->getScheduledCollectionUpdates() as $collection) {
            $this->triggers->touch(self::ownerOf($collection->getOwner()));
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->run();
        }
    }

    public function onConsoleTerminate(): void
    {
        $this->run();
    }

    private function run(): void
    {
        // Un compte supprimé entre-temps n'a plus rien à gagner.
        $users = array_values(array_filter(
            $this->triggers->drain(),
            fn (User $user): bool => null !== $user->getId() && $this->em->contains($user),
        ));

        if ([] === $users || $this->refreshing) {
            return;
        }

        $this->refreshing = true;
        try {
            $this->refresh->refresh($users);
        } catch (\Throwable $e) {
            $this->logger->error('Badges : le recalcul a échoué, le cron quotidien rattrapera.', ['exception' => $e]);
        } finally {
            $this->refreshing = false;
        }
    }

    private static function ownerOf(?object $entity): ?User
    {
        return match (true) {
            $entity instanceof ScheduledWorkout => $entity->getOwner(),
            $entity instanceof LoggedExercise => $entity->getScheduledWorkout()?->getOwner(),
            $entity instanceof LoggedSet => $entity->getLoggedExercise()?->getScheduledWorkout()?->getOwner(),
            $entity instanceof ImportedActivity => $entity->getOwner(),
            $entity instanceof Goal => $entity->getOwner(),
            // Une copie depuis le flux fait gagner l'auteur de l'original (Influenceur).
            $entity instanceof Workout => $entity->getCopiedFromSession()?->getOwner(),
            $entity instanceof LeagueMembership => $entity->getUser(),
            $entity instanceof User => $entity,
            default => null,
        };
    }
}
