<?php

declare(strict_types=1);

namespace App\Service\Planning;

use App\Entity\PlanItem;
use App\Entity\PlanTemplate;
use App\Entity\Workout;
use App\Enum\ScheduledStatus;
use App\Repository\ScheduledWorkoutRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Retirer une case d'une trame sans toucher au réalisé. */
final class PlanCellRemover
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ScheduledWorkoutRepository $scheduled,
    ) {
    }

    /**
     * Détache une case de la trame en PRÉSERVANT le réalisé : retire ses séances
     * datées encore PLANNED, garde celles faites ou manquées, et supprime la case.
     *
     * Rend la copie locale à nettoyer, **après un flush**, si plus aucune séance
     * datée ne la référence, sinon `null` : la supprimer casserait l'historique.
     */
    public function detach(PlanTemplate $template, PlanItem $item): ?Workout
    {
        $copy = $item->getWorkout();

        $kept = 0;
        foreach ($this->scheduled->findBySourcePlanItem($item) as $scheduled) {
            if (ScheduledStatus::PLANNED === $scheduled->getStatus()) {
                $this->em->remove($scheduled);
            } else {
                // La base coupe déjà ce lien : le garder ici ferait échouer l'écriture suivante.
                $scheduled->setSourcePlanItem(null);
                ++$kept;
            }
        }

        $template->removePlanItem($item);

        return null !== $copy && $copy->isPlanLocal() && 0 === $kept ? $copy : null;
    }
}
