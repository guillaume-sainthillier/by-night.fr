<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Elasticsearch;

use App\Repository\PlaceRepository;
use Elastica\Index;
use FOS\ElasticaBundle\Message\AsyncDeleteObjects;
use FOS\ElasticaBundle\Message\AsyncReplaceObjects;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Keeps the venues' search documents (the place index) in step with what the SQL bulk writes change behind Doctrine's
 * back, which the index's listener never sees: the nightly counts of events to come (UpcomingEventCounter), the venues
 * deleted without an event (EventlessPlaceRemover).
 */
final readonly class PlaceDocuments
{
    private const int CHUNK_SIZE = 500;

    public function __construct(
        private PlaceRepository $placeRepository,
        private MessageBusInterface $messageBus,
        #[Autowire(service: 'fos_elastica.index.place')]
        private Index $placeIndex,
    ) {
    }

    /**
     * Writes again the documents of these venues, those the index holds (Place::isSearchable()).
     *
     * @param list<int|string> $placeIds
     */
    public function refresh(array $placeIds): void
    {
        foreach (array_chunk($placeIds, self::CHUNK_SIZE) as $chunk) {
            $searchable = $this->placeRepository->onlySearchable($chunk);
            if ([] !== $searchable) {
                $this->messageBus->dispatch(new AsyncReplaceObjects($this->placeIndex->getName(), array_map(strval(...), $searchable)));
            }
        }
    }

    /**
     * Deletes the documents of these venues, deleted from the database.
     *
     * @param list<int> $placeIds
     */
    public function remove(array $placeIds): void
    {
        foreach (array_chunk($placeIds, self::CHUNK_SIZE) as $chunk) {
            $this->messageBus->dispatch(new AsyncDeleteObjects($this->placeIndex->getName(), array_map(strval(...), $chunk)));
        }
    }
}
