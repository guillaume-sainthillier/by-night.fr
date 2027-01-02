<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Elasticsearch;

use App\Entity\Event;
use App\Entity\Place;
use App\Factory\EventFactory;
use App\Factory\PlaceFactory;
use App\Tests\AppKernelTestCase;
use FOS\ElasticaBundle\Doctrine\ORM\IdRangePager;
use FOS\ElasticaBundle\Provider\PagerInterface;

final class PagerProvidersTest extends AppKernelTestCase
{
    public function testTheEventPagesHoldTheIndexableEventsByBlocksOfIds(): void
    {
        $ids = array_map(static fn (): ?int => EventFactory::createOne()->getId(), range(1, 3));
        EventFactory::createOne(['draft' => true]);
        EventFactory::createOne(['duplicateOf' => EventFactory::find($ids[0])]);

        $pager = $this->providePager('event', perPage: 2);

        self::assertInstanceOf(IdRangePager::class, $pager);
        self::assertSame(3, $pager->getNbResults());
        self::assertSame($ids, $this->getAllIds($pager, static fn (Event $event): ?int => $event->getId()));
    }

    public function testThePlacePagesLeaveOutTheVenuesWithoutAPage(): void
    {
        $searchable = PlaceFactory::createOne()->getId();
        PlaceFactory::createOne(['city' => null, 'country' => null]);

        $pager = $this->providePager('place', perPage: 2);

        self::assertInstanceOf(IdRangePager::class, $pager);
        self::assertContains($searchable, $this->getAllIds($pager, static fn (Place $place): ?int => $place->getId()));
        self::assertSame($pager->getNbResults(), \count($this->getAllIds($pager, static fn (Place $place): ?int => $place->getId())));
    }

    private function providePager(string $index, int $perPage): PagerInterface
    {
        $pager = self::getContainer()->get('fos_elastica.pager_provider_registry')->getProvider($index)->provide();
        $pager->setMaxPerPage($perPage);

        return $pager;
    }

    /**
     * @template T of object
     *
     * @param callable(T): ?int $getId
     *
     * @return list<?int>
     */
    private function getAllIds(PagerInterface $pager, callable $getId): array
    {
        $ids = [];
        for ($page = 1; $page <= $pager->getNbPages(); ++$page) {
            $pager->setCurrentPage($page);
            foreach ($pager->getCurrentPageResults() as $object) {
                $ids[] = $getId($object);
            }
        }

        return $ids;
    }
}
