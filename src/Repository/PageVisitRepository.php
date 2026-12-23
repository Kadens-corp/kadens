<?php

namespace App\Repository;

use App\Entity\PageVisit;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PageVisit>
 */
class PageVisitRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PageVisit::class);
    }

    /** Cette page a-t-elle été ouverte depuis ce jour, inclus ? */
    public function hasVisitedSince(User $user, string $page, \DateTimeImmutable $day): bool
    {
        return (int) $this->createQueryBuilder('v')
            ->select('COUNT(v.id)')
            ->andWhere('v.user = :user')
            ->andWhere('v.page = :page')
            ->andWhere('v.day >= :day')
            ->setParameter('user', $user)
            ->setParameter('page', $page)
            ->setParameter('day', $day, Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }
}
