<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Elasticsearch\Pager;

use App\Elasticsearch\RegisterListenersService;
use App\Repository\PlaceRepository;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Provider\PagerInterface;
use FOS\ElasticaBundle\Provider\PagerProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Pages the place index by blocks of ids, newest first (see IdRangePager), as the event index.
 *
 * FOSElastica's ORM provider pages with Doctrine's paginator: on the 340k venues of the dev base, each 5000-venue page
 * ran a SELECT DISTINCT over derived tables of the whole table at a deeper OFFSET, about 50 venues a second.
 */
#[AutoconfigureTag('fos_elastica.pager_provider', ['index' => self::INDEX_NAME])]
final readonly class PlacePagerProvider implements PagerProviderInterface
{
    public const string INDEX_NAME = 'place';

    public function __construct(
        private PlaceRepository $placeRepository,
        private EntityManagerInterface $entityManager,
        private RegisterListenersService $registerListenersService,
        private IdRangeCeilings $idRangeCeilings,
    ) {
    }

    public function provide(array $options = []): PagerInterface
    {
        $pager = new IdRangePager(
            $this->placeRepository->createSearchIndexQueryBuilder('p'),
            $this->idRangeCeilings->get(self::INDEX_NAME, $this->placeRepository->findMaxId(...)),
        );

        $this->registerListenersService->register($this->entityManager, $pager, $options);

        return $pager;
    }
}
