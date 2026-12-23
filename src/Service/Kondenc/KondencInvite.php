<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use App\Entity\User;
use App\Enum\ScheduledStatus;
use App\Repository\PageVisitRepository;
use App\Repository\ScheduledWorkoutRepository;

/**
 * À qui annoncer le KondenC, et quand (#142). Lu par la bannière de l'accueil et,
 * par le bootstrap, par celle du téléphone : les deux disent la même chose.
 *
 * La bannière s'efface une fois la page ouverte, sinon elle resterait six
 * semaines. Elle revient en janvier : les chiffres sont alors définitifs, et
 * l'avoir lu en décembre n'est pas l'avoir lu.
 */
final readonly class KondencInvite
{
    /** La clé de la page dans les visites (`PageVisits`). */
    public const string PAGE = 'kondenc';

    public function __construct(
        private KondencWindow $window,
        private ScheduledWorkoutRepository $schedule,
        private PageVisitRepository $visits,
    ) {
    }

    /** L'édition à annoncer, ou `null` : fermé, déjà lu, ou rien à raconter. */
    public function for(User $user): ?KondencEdition
    {
        $edition = $this->window->current();
        if (null === $edition || $this->visits->hasVisitedSince($user, self::PAGE, KondencWindow::phaseStart($edition))) {
            return null;
        }

        $counts = $this->schedule->countByStatusForOwnerIn($user, $edition->period->start, $edition->period->end);

        return ($counts[ScheduledStatus::DONE->value] ?? 0) > 0 ? $edition : null;
    }
}
