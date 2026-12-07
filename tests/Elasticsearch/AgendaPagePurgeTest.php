<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Elasticsearch;

use App\Cdn\AgendaPageCache;
use App\Elasticsearch\AgendaPagePurger;
use App\Elasticsearch\Handler\DeleteManyDocumentsByIdentifiersHandler;
use App\Elasticsearch\Handler\InsertManyDocumentsHandler;
use App\Elasticsearch\Handler\ReplaceManyDocumentsHandler;
use App\Elasticsearch\Message\DeleteManyDocumentsByIdentifiers;
use App\Elasticsearch\Message\InsertManyDocuments;
use App\Elasticsearch\Message\ReplaceManyDocuments;
use App\Entity\Event;
use App\Entity\Place;
use App\Factory\CityFactory;
use App\Factory\EventFactory;
use App\Factory\PlaceFactory;
use App\Message\PurgeCdnCacheTags;
use App\Tests\AppKernelTestCase;
use FOS\ElasticaBundle\Elastica\Client;
use FOS\ElasticaBundle\Elastica\NodePool\RoundRobinResurrect;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The agenda pages are purged once the search index holds an event's change, where the event was listed and where it
 * is now; the Elasticsearch node is a mock answering the reads of the stored documents and the writes.
 */
final class AgendaPagePurgeTest extends AppKernelTestCase
{
    private const array ELASTICSEARCH_HEADERS = ['content-type' => 'application/json', 'x-elastic-product' => 'Elasticsearch'];

    /** @var array<string, array<string, mixed>> the stored documents' _source, by id */
    private array $stored = [];

    /** @var list<array<string, mixed>> the bodies of the multi-gets */
    private array $multiGets = [];

    protected function setUp(): void
    {
        parent::setUp();

        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if (str_contains($url, '/_mget')) {
                $body = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);
                $this->multiGets[] = ['url' => $url, 'body' => $body];
                $docs = array_map(fn (string $id): array => isset($this->stored[$id])
                    ? ['_index' => 'event', '_id' => $id, 'found' => true, '_source' => $this->stored[$id]]
                    : ['_index' => 'event', '_id' => $id, 'found' => false], $body['ids']);

                return new MockResponse(json_encode(['docs' => $docs], \JSON_THROW_ON_ERROR), ['response_headers' => self::ELASTICSEARCH_HEADERS]);
            }

            return new MockResponse('{"took":1,"errors":false,"items":[]}', ['response_headers' => self::ELASTICSEARCH_HEADERS]);
        });
        self::getContainer()->set('fos_elastica.client.default', new Client([
            'hosts' => ['http://elasticsearch.test:9200'],
            'transport_config' => ['http_client' => new Psr18Client($http), 'node_pool' => RoundRobinResurrect::create()],
        ]));

        $this->transport()->reset();
    }

    public function testAnEventMovedToAnotherCityPurgesTheAgendaOfBoth(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $albi = CityFactory::createOne(['name' => 'Albi', 'latitude' => 43.9289, 'longitude' => 2.1464, 'country' => $toulouse->getCountry()]);
        $event = EventFactory::createOne(['place' => PlaceFactory::createOne(['city' => $albi, 'country' => $albi->getCountry()])]);
        $this->stored[(string) $event->getId()] = ['place' => [
            'city' => ['id' => $toulouse->getId(), 'location' => ['lat' => 43.604652, 'lon' => 1.444209]],
            'country' => ['id' => 'FR'],
        ]];
        $this->transport()->reset();

        $this->handler(ReplaceManyDocumentsHandler::class)(new ReplaceManyDocuments('event', Event::class, [$event->getId()]));

        self::assertEqualsCanonicalizing([
            AgendaPageCache::cityTag((int) $toulouse->getId()),
            AgendaPageCache::areaTag(43.604652, 1.444209),
            AgendaPageCache::cityTag((int) $albi->getId()),
            AgendaPageCache::areaTag(43.9289, 2.1464),
            'agenda-country-fr',
        ], $this->purgedTags());
        // Only the fields naming where the event is listed are read back
        self::assertSame('place.city.id,place.city.location,place.country.id', $this->multiGetSource());
    }

    public function testADeletedDocumentPurgesTheAgendaThatListedIt(): void
    {
        $this->stored['42'] = ['place' => [
            'city' => ['id' => 7, 'location' => ['lat' => 43.604652, 'lon' => 1.444209]],
            'country' => ['id' => 'FR'],
        ]];

        $this->handler(DeleteManyDocumentsByIdentifiersHandler::class)(new DeleteManyDocumentsByIdentifiers('event', [42, 43], false));

        self::assertEqualsCanonicalizing(
            ['agenda-city-7', AgendaPageCache::areaTag(43.604652, 1.444209), 'agenda-country-fr'],
            $this->purgedTags(),
        );
    }

    public function testANewDocumentPurgesTheAgendaOfItsCityWithoutReadingTheIndex(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $event = EventFactory::createOne(['place' => PlaceFactory::createOne(['city' => $toulouse, 'country' => $toulouse->getCountry()])]);
        $this->transport()->reset();

        $this->handler(InsertManyDocumentsHandler::class)(new InsertManyDocuments('event', Event::class, [$event->getId()]));

        self::assertContains(AgendaPageCache::cityTag((int) $toulouse->getId()), $this->purgedTags());
        self::assertSame([], $this->multiGets);
    }

    public function testThePurgeWaitsForTheIndexToMakeTheChangeSearchable(): void
    {
        $this->stored['42'] = ['place' => ['city' => ['id' => 7], 'country' => ['id' => 'FR']]];

        $this->handler(DeleteManyDocumentsByIdentifiersHandler::class)(new DeleteManyDocumentsByIdentifiers('event', [42], false));

        $envelopes = $this->transport()->getSent();
        self::assertCount(1, $envelopes);
        self::assertSame(AgendaPagePurger::DELAY_MS, $envelopes[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testTheOtherIndexesPurgeNoAgenda(): void
    {
        $place = PlaceFactory::createOne();
        $this->transport()->reset();

        $this->handler(ReplaceManyDocumentsHandler::class)(new ReplaceManyDocuments('place', Place::class, [$place->getId()]));
        $this->handler(DeleteManyDocumentsByIdentifiersHandler::class)(new DeleteManyDocumentsByIdentifiers('place', [42], false));

        self::assertSame([], $this->purgedTags());
        self::assertSame([], $this->multiGets);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function handler(string $class): object
    {
        $handler = self::getContainer()->get($class);
        self::assertInstanceOf($class, $handler);

        return $handler;
    }

    private function multiGetSource(): ?string
    {
        self::assertCount(1, $this->multiGets);
        parse_str((string) parse_url((string) $this->multiGets[0]['url'], \PHP_URL_QUERY), $query);

        return isset($query['_source']) ? (string) $query['_source'] : null;
    }

    /**
     * @return list<string>
     */
    private function purgedTags(): array
    {
        $tags = [];
        foreach ($this->transport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof PurgeCdnCacheTags) {
                array_push($tags, ...$message->tags);
            }
        }

        return $tags;
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.cdn');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
