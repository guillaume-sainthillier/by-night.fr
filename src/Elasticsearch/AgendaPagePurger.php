<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Elasticsearch;

use App\Cdn\AgendaPageCache;
use App\Cdn\CloudflareCdnPurger;
use App\Entity\Event;
use App\Message\PurgeCdnCacheTags;
use Elastica\Index;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Purges the agenda pages an event's document changes: those listing it where it was, read from the stored document
 * before the write, and where it is now (AgendaPageCache).
 *
 * The agenda reads the search index, so its pages are purged once the index holds the change, not with the flush that
 * made it: by the handlers of the document updates. The purge waits for the index to make the documents searchable
 * (its refresh_interval, fos_elastica.yaml), or the page asked again at once would be cached as it was.
 */
final readonly class AgendaPagePurger
{
    /** The event index's refresh_interval (5 s), and some margin */
    public const int DELAY_MS = 10_000;

    private const string SOURCE = 'place.city.id,place.city.location,place.country.id';

    public function __construct(
        #[Autowire(service: 'fos_elastica.index.event')]
        private Index $eventIndex,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function handles(string $indexName): bool
    {
        return $indexName === $this->eventIndex->getName();
    }

    /**
     * The tags of the agenda pages listing these documents as the index holds them.
     *
     * @param array<string|int> $documentIds
     *
     * @return list<string>
     */
    public function storedTags(array $documentIds): array
    {
        if ([] === $documentIds) {
            return [];
        }

        $response = $this->eventIndex->getClient()->mget([
            'index' => $this->eventIndex->getName(),
            'body' => ['ids' => array_map(strval(...), array_values($documentIds))],
            '_source' => self::SOURCE,
        ])->asArray();

        $tags = [];
        foreach ($response['docs'] ?? [] as $document) {
            if (!($document['found'] ?? false)) {
                continue;
            }

            $place = $document['_source']['place'] ?? [];
            $location = $place['city']['location'] ?? null;
            array_push($tags, ...AgendaPageCache::eventTags(
                isset($place['city']['id']) ? (int) $place['city']['id'] : null,
                isset($location['lat']) ? (float) $location['lat'] : null,
                isset($location['lon']) ? (float) $location['lon'] : null,
                isset($place['country']['id']) ? (string) $place['country']['id'] : null,
            ));
        }

        return $tags;
    }

    /**
     * @param list<string> $storedTags the tags of the documents before the write (storedTags())
     * @param object[]     $entities   the entities just written
     */
    public function purge(array $storedTags, array $entities): void
    {
        $tags = $storedTags;
        foreach ($entities as $entity) {
            if ($entity instanceof Event) {
                array_push($tags, ...AgendaPageCache::tagsOfEvent($entity));
            }
        }

        $tags = array_values(array_unique($tags));
        foreach (array_chunk($tags, CloudflareCdnPurger::MAX_FILES_PER_REQUEST) as $chunk) {
            $this->messageBus->dispatch(new PurgeCdnCacheTags($chunk), [new DelayStamp(self::DELAY_MS)]);
        }
    }
}
