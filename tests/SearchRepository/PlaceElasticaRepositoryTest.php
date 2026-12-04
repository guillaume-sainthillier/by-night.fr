<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\SearchRepository;

use App\Entity\Place;
use App\Factory\CityFactory;
use App\Factory\CountryFactory;
use App\Factory\PlaceFactory;
use App\SearchRepository\PlaceElasticaRepository;
use App\Tests\AppKernelTestCase;
use Elastica\Query;
use FOS\ElasticaBundle\Configuration\ManagerInterface;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use FOS\ElasticaBundle\Paginator\PaginatorAdapterInterface;
use FOS\ElasticaBundle\Provider\IndexableInterface;
use FOS\ElasticaBundle\Serializer\Callback;

/**
 * The venues are searched by their name, street, town and postal code, those without events to come too: "Bar à
 * Ongles de Lattes" found nothing while the venue's only events were years old, the search of the events listing only
 * what is still to come.
 */
final class PlaceElasticaRepositoryTest extends AppKernelTestCase
{
    /** @var list<array<string, mixed>> the queries the index got */
    private array $queries = [];

    public function testTheDocumentHoldsWhatTheSearchReads(): void
    {
        $city = CityFactory::createOne(['name' => 'Lattes', 'latitude' => 43.5675, 'longitude' => 3.9014]);
        $place = PlaceFactory::createOne([
            'name' => 'Le Bar À Ongles By V Lattes',
            'street' => 'Cc Grand Sud, Route De Carnon',
            'cityName' => 'Lattes',
            'cityPostalCode' => '34970',
            'city' => $city,
            'country' => $city->getCountry(),
        ]);

        /** @var Callback $serializer */
        $serializer = self::getContainer()->get('fos_elastica.index.place.serializer.callback');
        $document = json_decode($serializer->serialize($place), true, flags: \JSON_THROW_ON_ERROR);

        self::assertEqualsCanonicalizing(['id', 'name', 'street', 'cityName', 'cityPostalCode', 'city', 'upcomingEvents'], array_keys($document));
        self::assertSame('Le Bar À Ongles By V Lattes', $document['name']);
        self::assertSame(0, $document['upcomingEvents']);
        self::assertSame(['id' => $city->getId(), 'location' => ['lat' => 43.5675, 'lon' => 3.9014]], $document['city']);
    }

    /**
     * A venue has a page in its city or its country: one without either has none to lead to.
     */
    public function testOnlyTheVenuesWithAPageAreIndexed(): void
    {
        $indexable = self::getContainer()->get('fos_elastica.indexable');
        self::assertInstanceOf(IndexableInterface::class, $indexable);

        $inACity = PlaceFactory::createOne(['city' => CityFactory::createOne()]);
        $inACountry = PlaceFactory::createOne(['city' => null, 'country' => CountryFactory::createOne()]);
        $nowhere = PlaceFactory::createOne(['city' => null, 'country' => null]);

        self::assertSame(
            [true, true, false],
            array_map(static fn (Place $place): bool => $indexable->isObjectIndexable('place', $place), [$inACity, $inACountry, $nowhere]),
        );
    }

    /**
     * Every word is required, in one field or another, but the French stop words: "Bar à Ongles de Lattes" finds the
     * venue whose name and town hold "bar", "ongles" and "lattes" (the index's text_search analyzer drops "à" and "de").
     */
    public function testEveryWordButTheStopWordsIsRequiredAcrossTheFields(): void
    {
        $this->repository()->findWithSearch('Bar à Ongles de Lattes');

        $words = $this->keywords()['dis_max']['queries'][0]['multi_match'];
        self::assertSame('Bar à Ongles de Lattes', $words['query']);
        self::assertSame('cross_fields', $words['type']);
        self::assertSame('and', $words['operator']);
        self::assertSame('text_search', $words['analyzer']);
        self::assertSame(['name^5', 'cityName^2', 'cityPostalCode^2', 'street'], $words['fields']);
    }

    /**
     * Among the venues naming all the words, those with events to come first, then by relevance; the hits are loaded
     * from the database by their _id.
     */
    public function testTheVenuesWithEventsToComeComeFirst(): void
    {
        $this->repository()->findWithSearch('bikini');

        $query = $this->queries[0];
        self::assertSame('upcomingEvents', $query['query']['bool']['must'][0]['function_score']['functions'][0]['field_value_factor']['field']);
        self::assertSame([['_score' => ['order' => 'desc']], ['upcomingEvents' => ['order' => 'desc']]], $query['sort']);
        self::assertFalse($query['_source']);
    }

    /**
     * The search came from a city page: the venues of that city and around it count up to three times as much.
     */
    public function testTheVenuesAroundTheCityOfThePageComeFirst(): void
    {
        $toulouse = CityFactory::createOne(['latitude' => 43.60426, 'longitude' => 1.44367]);

        $this->repository()->findWithSearch('bikini', $toulouse);

        $nearby = $this->queries[0]['query']['function_score']['functions'][1]['gauss']['city.location'];
        self::assertSame(\sprintf('%F,%F', 43.60426, 1.44367), $nearby['origin']);
    }

    /**
     * The header search finds a venue from the beginnings of its words ("bar ongl"), and marks them.
     */
    public function testTheHeaderSearchFindsTheBeginningsOfTheWords(): void
    {
        $this->repository()->findWithHighlightsPaginated('bar ongl')->getNbResults();

        $typed = $this->keywords()['dis_max']['queries'][2]['multi_match'];
        self::assertSame(['name.autocomplete^5', 'cityName.autocomplete^2'], $typed['fields']);
        self::assertSame('and', $typed['operator']);
        self::assertSame(['name', 'cityName'], array_keys($this->queries[0]['highlight']['fields']));
    }

    /**
     * "Gouville-Sur-Mer" came after every venue of Gouville-sur-Mer with events to come, "Village" after hundreds of
     * village halls: the venue named exactly as typed (case, accents, punctuation and a leading article aside) gains a
     * fixed score once the events to come are counted, above what the words of any other venue weigh, and still ranks
     * by its events among its namesakes.
     */
    public function testTheVenueNamedExactlyAsTypedComesFirst(): void
    {
        $this->repository()->findWithSearch('le havre');

        $exact = $this->queries[0]['query']['bool']['should'][0]['constant_score'];
        self::assertSame(['name.exact' => 'le havre'], $exact['filter']['match']);
        self::assertGreaterThan(1, $exact['boost']);
    }

    /**
     * The whole name is compared words only: what the index does with "Le Havre-Sur-Mer !" and what it does with
     * "havre sur mer" give the same term.
     */
    public function testTheExactNameIgnoresPunctuationAccentsAndTheLeadingArticle(): void
    {
        $configManager = self::getContainer()->get('fos_elastica.config_manager');
        self::assertInstanceOf(ManagerInterface::class, $configManager);
        $analysis = $configManager->getIndexConfiguration('place')->getSettings()['analysis'];

        self::assertSame(['punctuation_space', 'leading_article'], $analysis['analyzer']['place_exact']['char_filter']);
        self::assertSame('keyword', $analysis['analyzer']['place_exact']['tokenizer']);
        self::assertSame(['icu_folding', 'lowercase', 'trim'], $analysis['analyzer']['place_exact']['filter']);
    }

    private function repository(): PlaceElasticaRepository
    {
        $finder = $this->createStub(PaginatedFinderInterface::class);
        $capture = function (Query $query): PaginatorAdapterInterface {
            $this->queries[] = $query->toArray();

            return $this->createStub(PaginatorAdapterInterface::class);
        };
        $finder->method('createPaginatorAdapter')->willReturnCallback($capture);
        $finder->method('createHybridPaginatorAdapter')->willReturnCallback($capture);

        return new PlaceElasticaRepository($finder);
    }

    /**
     * @return array<string, mixed> the words' query, inside the ranking of the venues with events to come
     */
    private function keywords(): array
    {
        return $this->queries[0]['query']['bool']['must'][0]['function_score']['query'];
    }
}
