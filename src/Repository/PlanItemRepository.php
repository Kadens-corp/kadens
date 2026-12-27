<?php

namespace App\Repository;

use App\Entity\PlanItem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PlanItem>
 */
class PlanItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PlanItem::class);
    }

    /**
     * @param list<string> $uuids
     *
     * @return list<PlanItem>
     */
    public function findByUuids(array $uuids): array
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.uuid IN (:uuids)')
            ->setParameter('uuids', $uuids, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();
    }

    //    /**
    //     * @return PlanItem[] Returns an array of PlanItem objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('p')
    //            ->andWhere('p.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('p.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?PlanItem
    //    {
    //        return $this->createQueryBuilder('p')
    //            ->andWhere('p.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
