<?php

namespace App\Repository;

use App\Entity\TitleReign;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TitleReign>
 */
class TitleReignRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TitleReign::class);
    }

    /**
     * Le règne que celui-ci vient de battre : clos à l'instant où il s'ouvre, sur
     * une valeur plus basse. Null pour un titre vacant, remis à zéro, ou repris
     * après une révocation ou un départ : personne n'a alors été battu.
     */
    public function beatenBy(TitleReign $reign): ?TitleReign
    {
        /** @var TitleReign|null */
        return $this->createQueryBuilder('r')
            ->andWhere('r.league = :league')
            ->andWhere('r.badge = :badge')
            ->andWhere('r.until = :since')
            ->andWhere('r.value < :value')
            ->setParameter('league', $reign->getLeague())
            ->setParameter('badge', $reign->getBadge())
            ->setParameter('since', $reign->getSince())
            ->setParameter('value', $reign->getValue())
            ->orderBy('r.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
