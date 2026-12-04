<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Repository;

use App\Entity\MergedTag;
use App\Entity\Tag;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MergedTag>
 */
class MergedTagRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MergedTag::class);
    }

    /**
     * The tag a merged tag's id now leads to.
     */
    public function findTagByFormerId(int $formerId): ?Tag
    {
        return $this->findOneBy(['formerId' => $formerId])?->getTag();
    }

    /**
     * The tag a merged tag's slug now leads to (the older URLs without an id).
     */
    public function findTagByFormerSlug(string $formerSlug): ?Tag
    {
        return $this->findOneBy(['formerSlug' => $formerSlug], ['id' => 'ASC'])?->getTag();
    }
}
