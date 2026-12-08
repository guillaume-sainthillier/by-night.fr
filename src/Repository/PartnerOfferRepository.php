<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Repository;

use App\Entity\PartnerOffer;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PartnerOffer>
 */
final class PartnerOfferRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PartnerOffer::class);
    }

    /**
     * The offers shown on that day, with the cities and venues they are matched on: a few dozen rows at most.
     *
     * @return list<PartnerOffer>
     */
    public function findAllShownOn(DateTimeImmutable $day): array
    {
        return $this
            ->createQueryBuilder('o')
            ->addSelect('cities', 'places')
            ->leftJoin('o.cities', 'cities')
            ->leftJoin('o.places', 'places')
            ->where('o.enabled = true')
            ->andWhere('o.startDate IS NULL OR o.startDate <= :day')
            ->andWhere('o.endDate IS NULL OR o.endDate >= :day')
            ->setParameter('day', $day->format('Y-m-d'))
            ->getQuery()
            ->getResult();
    }
}
