<?php

declare(strict_types=1);

namespace App\Service\Badge;

use App\Entity\Badge;
use App\Entity\League;
use App\Entity\TitleReign;
use App\Enum\BadgeFamily;
use App\Repository\BadgeRepository;
use App\Repository\TitleReignRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Désigne le détenteur de chaque titre d'une ligue (#145).
 *
 * Un titre a **un seul détenteur par ligue** : le membre présent qui a la
 * meilleure valeur (`TitleMetric`), le premier arrivé à égalité. Les titres ne
 * s'activent qu'à partir de trois membres. Comme les badges personnels, tout
 * est recalculé : un record dont la séance disparaît fait passer le titre au
 * suivant, un membre qui quitte la ligue le perd.
 *
 * Le règne en cours (`until` null) reste le même tant que le détenteur ne
 * change pas, seules sa valeur et sa preuve bougent. Quand il change de main,
 * l'ancien règne se clôt et laisse la trace « Ancien Squatteur, du 03/09 au
 * 12/11 » : au moment du record qui l'a battu, ou maintenant si le titre
 * change de main pour une autre raison (révocation, départ).
 */
final class TitleKeeper
{
    public function __construct(
        private readonly BadgeFactsLoader $loader,
        private readonly BadgeRepository $badges,
        private readonly TitleReignRepository $reigns,
        private readonly BadgeClock $clock,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<TitleReign> les règnes ouverts par ce calcul */
    public function sync(League $league): array
    {
        if (!$this->clock->isEnabled()) {
            return [];
        }

        $titles = $this->badges->findBy(['family' => BadgeFamily::TITLE, 'active' => true]);
        $members = $league->titlesAreActive() ? $league->activeMemberships() : [];

        $facts = [];
        foreach ($members as $membership) {
            $loaded = $this->loader->load($membership->getUser());
            if (null !== $loaded) {
                $facts[] = $loaded;
            }
        }

        $opened = [];
        foreach ($titles as $title) {
            $reign = $this->reconcile($league, $title, $this->holder($title, $facts));
            if (null !== $reign) {
                $opened[] = $reign;
            }
        }

        $this->em->flush();

        return $opened;
    }

    /**
     * @param list<Fact\BadgeFacts> $facts
     *
     * @return array{facts: Fact\BadgeFacts, value: float, at: \DateTimeImmutable, proof: list<string>}|null
     */
    private function holder(Badge $title, array $facts): ?array
    {
        $holder = null;
        foreach ($facts as $personal) {
            $best = TitleMetric::best($title, $personal);
            if (null === $best) {
                continue;
            }
            $better = null === $holder
                || $best['value'] > $holder['value'] + 1e-9
                || (abs($best['value'] - $holder['value']) <= 1e-9 && $best['at'] < $holder['at']);
            if ($better) {
                $holder = ['facts' => $personal] + $best;
            }
        }

        return $holder;
    }

    /**
     * @param array{facts: Fact\BadgeFacts, value: float, at: \DateTimeImmutable, proof: list<string>}|null $holder
     */
    private function reconcile(League $league, Badge $title, ?array $holder): ?TitleReign
    {
        $current = $this->reigns->findOneBy(['league' => $league, 'badge' => $title, 'until' => null]);
        $now = $this->clock->now();

        if (null === $holder) {
            if (null !== $current) {
                $current->setUntil($this->vacancyDate($title, $current, $now));
            }

            return null;
        }

        $user = $holder['facts']->user;

        if (null !== $current && $current->getHolder()->getId() === $user->getId()) {
            $current->setValue($holder['value'])->setProof($holder['proof']);

            return null;
        }

        $since = $holder['at'];
        if (null !== $current) {
            // Battu par un record plus récent que le règne : il s'arrête au
            // record. Sinon (révocation, départ), il s'arrête maintenant.
            $until = $holder['at'] > $current->getSince() ? $holder['at'] : $now;
            $current->setUntil($until);
            $since = $until;
        }

        $reign = new TitleReign($league, $title, $user, $holder['value'], $since, $holder['proof']);
        $this->em->persist($reign);

        return $reign;
    }

    /** Un titre du mois se libère au premier du mois, pas au passage du cron. */
    private function vacancyDate(Badge $title, TitleReign $current, \DateTimeImmutable $now): \DateTimeImmutable
    {
        if (!TitleMetric::resetsMonthly($title)) {
            return $now;
        }

        $monthStart = $now->modify('first day of this month')->setTime(0, 0);

        return $monthStart > $current->getSince() ? $monthStart : $now;
    }
}
