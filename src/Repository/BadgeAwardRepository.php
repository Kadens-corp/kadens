<?php

namespace App\Repository;

use App\Entity\BadgeAward;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BadgeAward>
 */
class BadgeAwardRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BadgeAward::class);
    }

    /**
     * Les gains de cette période, révoqués exclus, badge compris.
     *
     * @return list<BadgeAward>
     */
    public function wonBetween(User $user, \DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        $utc = new \DateTimeZone('UTC');

        /** @var list<BadgeAward> */
        return $this->createQueryBuilder('a')
            ->addSelect('b')
            ->join('a.badge', 'b')
            ->andWhere('a.user = :user')
            ->andWhere('a.revokedAt IS NULL')
            ->andWhere('a.awardedAt >= :from')
            ->andWhere('a.awardedAt < :until')
            ->setParameter('user', $user)
            ->setParameter('from', $from->setTimezone($utc))
            ->setParameter('until', $until->setTimezone($utc))
            ->getQuery()
            ->getResult();
    }
}
