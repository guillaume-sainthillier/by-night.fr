<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\SearchRepository;

use App\App\Location;
use App\Entity\City;
use App\Entity\Country;
use App\Enum\Category;
use App\Enum\PricePreset;
use App\Search\DateRange;
use App\Search\DuplicateSearch;
use App\Search\SearchEvent;
use App\SearchRepository\EventElasticaRepository;
use App\SearchRepository\Fuzzy;
use DateTimeImmutable;
use Elastica\Query;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use FOS\ElasticaBundle\Paginator\PaginatorAdapterInterface;
use PHPUnit\Framework\TestCase;
use Silarhi\TimeBundle\Calendar\AppCalendar;
use stdClass;

/**
 * The agenda query is built per session: an event is listed when one of its sessions
 * overlaps the requested window, and sorted by the soonest-ending session in it.
 */
final class EventElasticaRepositoryTest extends TestCase
{
    private EventElasticaRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new EventElasticaRepository($this->createStub(PaginatedFinderInterface::class));
    }

    public function testEventsAreFilteredAndSortedBySessionsOverlappingTheWindow(): void
    {
        $search = new SearchEvent()
            ->setFrom(new DateTimeImmutable('2026-10-10'))
            ->setTo(new DateTimeImmutable('2026-10-12'));

        $query = $this->repository->createSearchQuery($search)->toArray();

        $overlapping = ['bool' => ['filter' => [
            ['range' => ['sessions.endAt' => ['gte' => '2026-10-10']]],
            ['range' => ['sessions.startAt' => ['lte' => '2026-10-12']]],
        ]]];

        self::assertEquals(
            [['nested' => ['path' => 'sessions', 'query' => $overlapping]]],
            $query['query']['bool']['filter'],
            'A session, not the overall range, must overlap the window.',
        );
        self::assertEquals(
            [['sessions.endAt' => ['order' => 'asc', 'mode' => 'min', 'nested' => ['path' => 'sessions', 'filter' => $overlapping]]]],
            $query['sort'],
            'Sorted by the soonest-ending session inside the window.',
        );
    }

    public function testAnOpenEndedSearchOnlyRequiresASessionStillToCome(): void
    {
        $search = new SearchEvent()->setFrom(new DateTimeImmutable('2026-10-10'));

        $query = $this->repository->createSearchQuery($search)->toArray();

        $stillToCome = ['bool' => ['filter' => [
            ['range' => ['sessions.endAt' => ['gte' => '2026-10-10']]],
        ]]];

        self::assertEquals([['nested' => ['path' => 'sessions', 'query' => $stillToCome]]], $query['query']['bool']['filter']);
        self::assertEquals(
            [['sessions.endAt' => ['order' => 'asc', 'mode' => 'min', 'nested' => ['path' => 'sessions', 'filter' => $stillToCome]]]],
            $query['sort'],
        );
    }

    /**
     * Elasticsearch stops counting at 10 000 hits by default: the agenda of France read "sur 10 000" events.
     */
    public function testTheAgendaCountsAllItsEvents(): void
    {
        self::assertTrue($this->repository->createSearchQuery(new SearchEvent())->toArray()['track_total_hits']);
        self::assertTrue($this->repository->createSearchQuery(new SearchEvent()->setTerm('jazz'))->toArray()['track_total_hits']);
    }

    /**
     * The ten "Marché de Noël" equally relevant come by date, not in index order.
     */
    public function testATermSearchIsSortedByRelevanceThenByDate(): void
    {
        $search = new SearchEvent()->setTerm('jazz');

        $query = $this->repository->createSearchQuery($search)->toArray();

        self::assertArrayHasKey('must', $query['query']['bool']);
        self::assertSame(['_score' => ['order' => 'desc']], $query['sort'][0]);
        self::assertSame(['sessions.endAt'], array_keys($query['sort'][1]));
        self::assertCount(2, $query['sort'], 'No distance: a search page has no location');
    }

    /**
     * A category page lists the events of its category: a term on the category stored on them.
     */
    public function testACategoryPageListsTheEventsStoredInItsCategory(): void
    {
        self::assertEquals(['term' => ['categorySlug' => 'concert']], $this->typeFilterOf(Category::Concert));
    }

    /**
     * Famille and Étudiant are audiences too: their pages list the events of the category, and those classified in the
     * audience last night, a term and not its full-text search (~0.1 s).
     */
    public function testTheFamilyPageListsTheEventsOfTheCategoryAndOfTheAudience(): void
    {
        self::assertEquals(['bool' => [
            'should' => [['term' => ['categorySlug' => 'famille']], ['term' => ['agendaTypes' => 'family']]],
            'minimum_should_match' => 1,
        ]], $this->typeFilterOf(Category::Family));
    }

    /**
     * The API's category: a term on the category stored on the event, a filter that scores nothing.
     */
    public function testACategoryListsTheEventsOfThatCategory(): void
    {
        $bool = $this->repository->createSearchQuery(new SearchEvent()->setCategory(Category::Market))->toArray()['query']['bool'];

        self::assertContainsEquals(['term' => ['categorySlug' => 'marche']], $bool['filter']);
        self::assertArrayNotHasKey('must', $bool);
    }

    /**
     * The type is a filter, which scores nothing: its page is sorted by date, so its days
     * follow each other (AgendaSection), where relevance scattered them.
     */
    public function testATypePageIsSortedByDate(): void
    {
        $query = $this->repository->createSearchQuery(new SearchEvent()->setCategory(Category::Concert))->toArray();

        self::assertArrayNotHasKey('must', $query['query']['bool']);
        self::assertArrayHasKey('sessions.endAt', $query['sort'][0]);
    }

    public function testKeywordsTypedOnATypePageNarrowItDown(): void
    {
        $search = new SearchEvent()->setCategory(Category::Concert)->setTerm('jazz');

        $bool = $this->repository->createSearchQuery($search)->toArray()['query']['bool'];

        self::assertSame('jazz', $this->keywordsOf($bool['must'][0]));
        self::assertEquals($this->typeFilterOf(Category::Concert), $bool['filter'][1], 'The keywords used to replace the type');
    }

    public function testTheDateCountsKeepTheFiltersOfThePageButItsDates(): void
    {
        $search = new SearchEvent()
            ->setFrom(new DateTimeImmutable('2026-10-10'))
            ->setTo(new DateTimeImmutable('2026-10-12'))
            ->setLieux([12])
            ->setCategory(Category::Concert)
            ->setTagId(7)
            ->setTerm('jazz');

        $dates = $this->repository->createFacetsQuery($search, [
            'today' => new DateRange(new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10')),
            'anytime' => new DateRange(new DateTimeImmutable('2026-10-10')),
        ], 6)->toArray()['aggs']['dates'];

        $filters = $dates['filter']['bool']['filter'];
        self::assertContains(['terms' => ['place.id' => [12]]], $filters, 'A venue page counts its own dates');
        self::assertEquals($this->typeFilterOf(Category::Concert), $filters[1]);
        self::assertSame('jazz', $this->keywordsOf($filters[2]));
        self::assertSame(7, $filters[3]['bool']['should'][0]['term']['category.id']);
        self::assertCount(4, $filters, 'The window of the page is left out: each date is its own window');

        self::assertEquals(
            ['nested' => ['path' => 'sessions', 'query' => ['bool' => ['filter' => [
                ['range' => ['sessions.endAt' => ['gte' => '2026-10-10']]],
                ['range' => ['sessions.startAt' => ['lte' => '2026-10-10']]],
            ]]]]],
            $dates['aggs']['windows']['filters']['filters']['today'],
        );
        self::assertEquals(
            ['nested' => ['path' => 'sessions', 'query' => ['bool' => ['filter' => [
                ['range' => ['sessions.endAt' => ['gte' => '2026-10-10']]],
            ]]]]],
            $dates['aggs']['windows']['filters']['filters']['anytime'],
        );
    }

    /**
     * A type link keeps the dates, the venue, the category and the keywords of the page, but
     * not its type, which it replaces. It counts the events its page's type filter found last
     * night (Event::$agendaTypes), not that full-text search again.
     */
    public function testTheTypeCountsKeepTheDatesTheVenueTheCategoryAndTheKeywords(): void
    {
        $search = new SearchEvent()
            ->setFrom(new DateTimeImmutable('2026-10-10'))
            ->setLieux([12])
            ->setCategory(Category::Show)
            ->setTagId(7)
            ->setTerm('jazz');

        $types = $this->repository->createFacetsQuery($search, [], 6)->toArray()['aggs']['types'];

        $filters = $types['filter']['bool']['filter'];
        self::assertCount(4, $filters);
        self::assertEquals(['nested' => ['path' => 'sessions', 'query' => ['bool' => ['filter' => [
            ['range' => ['sessions.endAt' => ['gte' => '2026-10-10']]],
        ]]]]], $filters[0]);
        self::assertEquals(['terms' => ['place.id' => [12]]], $filters[1]);
        self::assertSame('jazz', $this->keywordsOf($filters[2]));
        self::assertEquals(['term' => ['category.id' => 7]], $filters[3]['bool']['should'][0]);

        $counts = $types['aggs']['types']['filters']['filters'];
        self::assertSame(['all', ...array_column(Category::cases(), 'value')], array_keys($counts));
        self::assertEquals(['match_all' => new stdClass()], $counts['all']);
        self::assertEquals(['term' => ['categorySlug' => 'concert']], $counts['concert']);
        self::assertArrayNotHasKey('typeCategories', $this->repository->createFacetsQuery($search, [], 6)->toArray()['aggs'], 'No categories asked');
    }

    /**
     * The busiest categories of each type keep the filters of the type but the category, which
     * their links replace.
     */
    public function testEachTypeCountsItsBusiestCategoriesWithoutTheCategoryOfThePage(): void
    {
        $search = new SearchEvent()
            ->setFrom(new DateTimeImmutable('2026-10-10'))
            ->setLieux([12])
            ->setTagId(7)
            ->setTerm('jazz');

        $categories = $this->repository->createFacetsQuery($search, [], 6, 4)->toArray()['aggs']['typeCategories'];

        $filters = $categories['filter']['bool']['filter'];
        self::assertCount(3, $filters, 'The category of the page is left out');
        self::assertEquals(['terms' => ['place.id' => [12]]], $filters[1]);
        self::assertSame('jazz', $this->keywordsOf($filters[2]));
        self::assertSame(array_column(Category::cases(), 'value'), array_keys($categories['aggs']['types']['filters']['filters']));
        self::assertSame(['terms' => ['field' => 'category.id', 'size' => 4]], $categories['aggs']['types']['aggs']['categories']);
    }

    public function testTheCountsLeaveOutTheEventsOverBeforeTheEarliestWindow(): void
    {
        $search = new SearchEvent()->setFrom(new DateTimeImmutable('2026-10-12'));
        $dates = [
            'anytime' => new DateRange(new DateTimeImmutable('2026-10-10')),
            'tomorrow' => new DateRange(new DateTimeImmutable('2026-10-11'), new DateTimeImmutable('2026-10-11')),
        ];

        $query = $this->repository->createFacetsQuery($search, $dates, 6)->toArray();

        self::assertEquals([['nested' => ['path' => 'sessions', 'query' => ['bool' => ['filter' => [
            ['range' => ['sessions.endAt' => ['gte' => '2026-10-10']]],
        ]]]]]], $query['query']['bool']['filter']);
    }

    public function testTheAudiencesOfTheEventsToComeAreNamedByTheirFullTextSearch(): void
    {
        $query = $this->repository->createAgendaTypesQuery(new DateTimeImmutable('2026-10-10'))->toArray();

        self::assertEquals([
            ['nested' => ['path' => 'sessions', 'query' => ['bool' => ['filter' => [
                ['range' => ['sessions.endAt' => ['gte' => '2026-10-10']]],
            ]]]]],
        ], $query['query']['bool']['filter']);
        self::assertSame(['family', 'student'], array_map(static fn (array $clause): string => $clause['bool']['_name'], $query['query']['bool']['should']));
        // The full-text search of the families, named
        self::assertContains('famille enfants', array_map($this->keywordsOf(...), $query['query']['bool']['should'][0]['bool']['should']));
        self::assertFalse($query['_source']);
    }

    /**
     * All the synonyms of a type page together matched almost nothing ("étudiant": 0 of
     * 4,266 upcoming events in Toulouse): an event naming any one of them is classified in
     * the type too, on top of what the keywords query finds.
     */
    public function testAnEventNamingAnyTermOfATypeIsClassifiedInIt(): void
    {
        // The named clause of the student page, the last type
        $anyTerm = $this->repository->createAgendaTypesQuery(new DateTimeImmutable('2026-10-10'))->toArray()['query']['bool']['should'][1]['bool'];
        self::assertSame('student', $anyTerm['_name']);

        self::assertSame(1, $anyTerm['minimum_should_match']);
        self::assertContains(['multi_match' => [
            'query' => 'boîte de nuit',
            'type' => 'phrase',
            'fields' => ['name^5', 'name.heavy^5', 'category.name^3', 'type'],
        ]], $anyTerm['should']);
        self::assertContains(
            ['nested' => ['path' => 'themes', 'query' => ['match_phrase' => ['themes.name' => 'soirée']]]],
            $anyTerm['should'],
        );
        self::assertContains('soirée étudiant bar discothèque boîte de nuit after work', array_map($this->keywordsOf(...), $anyTerm['should']), 'What the keywords query found stays classified');
    }

    /**
     * A venue link keeps the dates, the type, the category and the keywords; the venues counted
     * are those around, not only the venue of the page.
     */
    public function testTheVenueCountsKeepTheDatesTheTypeTheCategoryAndTheKeywords(): void
    {
        $search = new SearchEvent()
            ->setFrom(new DateTimeImmutable('2026-10-10'))
            ->setLieux([12])
            ->setCategory(Category::Concert)
            ->setTagId(7)
            ->setTerm('jazz');

        $places = $this->repository->createFacetsQuery($search, [], 6)->toArray()['aggs']['places'];

        $filters = $places['filter']['bool']['filter'];
        self::assertCount(4, $filters, 'The venue of the page is left out');
        self::assertEquals($this->typeFilterOf(Category::Concert), $filters[1]);
        self::assertSame('jazz', $this->keywordsOf($filters[2]));
        self::assertEquals(['term' => ['category.id' => 7]], $filters[3]['bool']['should'][0]);
        self::assertSame(['field' => 'place.id', 'size' => 6], $places['aggs']['ids']['terms']);
    }

    public function testAPriceShortcutListsTheEventsStartingAtMostAtItsPrice(): void
    {
        $filters = $this->repository->createSearchQuery(new SearchEvent()->setPrice(PricePreset::Under20))->toArray()['query']['bool']['filter'];

        self::assertContains(['range' => ['startingPrice' => ['lte' => 20]]], $filters);
        self::assertContains(
            ['range' => ['startingPrice' => ['lte' => 0]]],
            $this->repository->createSearchQuery(new SearchEvent()->setPrice(PricePreset::Free))->toArray()['query']['bool']['filter'],
            'Free: a starting price of 0',
        );
    }

    /**
     * A price link keeps the dates, the venue, the type, the category and the keywords, but not the price of the page,
     * which it replaces; every other count keeps it.
     */
    public function testThePriceCountsKeepEveryFilterButThePrice(): void
    {
        $search = new SearchEvent()
            ->setFrom(new DateTimeImmutable('2026-10-10'))
            ->setLieux([12])
            ->setCategory(Category::Concert)
            ->setTagId(7)
            ->setTerm('jazz')
            ->setPrice(PricePreset::Under10);

        $aggregations = $this->repository->createFacetsQuery($search, ['anytime' => new DateRange(new DateTimeImmutable('2026-10-10'))], 6, 4)->toArray()['aggs'];

        $filters = $aggregations['prices']['filter']['bool']['filter'];
        self::assertCount(5, $filters, 'The price of the page is left out');
        self::assertNotContains(['range' => ['startingPrice' => ['lte' => 10]]], $filters);
        self::assertEquals(['terms' => ['place.id' => [12]]], $filters[1]);
        self::assertEquals($this->typeFilterOf(Category::Concert), $filters[2]);

        $counts = $aggregations['prices']['aggs']['prices']['filters']['filters'];
        self::assertSame(['any', 'free', 'under_10', 'under_20', 'under_50'], array_keys($counts));
        self::assertEquals(['match_all' => new stdClass()], $counts['any'], 'Every price, the unknown ones included');
        self::assertSame(['range' => ['startingPrice' => ['lte' => 50]]], $counts['under_50']);

        foreach (['dates', 'types', 'places', 'typeCategories'] as $name) {
            self::assertContains(['range' => ['startingPrice' => ['lte' => 10]]], $aggregations[$name]['filter']['bool']['filter'], \sprintf('The %s keep the price', $name));
        }
    }

    public function testCountsWithoutFiltersMatchAll(): void
    {
        $query = $this->repository->createFacetsQuery(new SearchEvent(), ['anytime' => new DateRange(new DateTimeImmutable('2026-10-10'))], 6)->toArray();

        // The date counts keep no window of the page: an empty bool query would be sent as "bool": [], which
        // Elasticsearch rejects
        self::assertEquals(['match_all' => new stdClass()], $query['aggs']['dates']['filter']);
        self::assertSame(0, $query['size']);
    }

    /**
     * Themes are nested documents: a theme name among the fields of the multi_match was never searched. A term found
     * in a theme name lists the event as one found in its own fields does.
     */
    public function testKeywordsAreSearchedInTheNamesOfTheThemesToo(): void
    {
        $themes = $this->keywordClauses('jazz manouche')['themes.name'];

        self::assertEquals(['nested' => [
            'path' => 'themes',
            'score_mode' => 'max',
            'query' => ['match' => ['themes.name' => ['query' => 'jazz manouche', 'operator' => 'and']]],
            'boost' => 2,
        ]], $themes);
    }

    /**
     * Each word in any of the fields that name the event: "concert toulouse" finds the event named "Concert" in
     * Toulouse, which needed both words in the same field. One analyzer for all the fields, which read their words alike
     * under several names: without it, each name is a group the words must all be found in.
     */
    public function testTheWordsAreFoundAcrossTheFieldsNamingTheEvent(): void
    {
        $clauses = $this->keywordClauses('concert toulouse');

        $asTyped = $clauses['name^5']['multi_match'];
        self::assertSame('cross_fields', $asTyped['type']);
        self::assertSame('and', $asTyped['operator']);
        self::assertSame('french_search', $asTyped['analyzer']);
        self::assertContains('place.cityName^2', $asTyped['fields']);

        $inflected = $clauses['name.heavy^5']['multi_match'];
        self::assertSame('cross_fields', $inflected['type']);
        self::assertSame('french_heavy_search', $inflected['analyzer']);
        self::assertSame(['name.heavy^5', 'place.cityName.heavy^2'], $inflected['fields'], 'Not the venue: "salsa" found the venue named "Ferme De Salsas"');
    }

    /**
     * A rare look-alike outscored the word searched ("toulouse" found the Zénith of Toulon first): a typo is forgiven
     * in the name only, scored below any other way of holding the words.
     */
    public function testATypoNeverOutranksTheWordsAsTyped(): void
    {
        $clauses = $this->keywordClauses('concrt');

        $typo = $clauses['name']['multi_match'];
        self::assertSame(Fuzzy::FUZZINESS, $typo['fuzziness']);
        self::assertSame(['name'], $typo['fields']);
        foreach ($clauses as $fields => $clause) {
            if ('name' !== $fields) {
                self::assertGreaterThan($typo['boost'], $clause['multi_match']['boost'] ?? $clause['nested']['boost'], $fields);
            }
        }
    }

    /**
     * A search with the city of the visitor (/recherche from a city page): its events and those around count up to
     * three times, the others are still found.
     */
    public function testTheEventsAroundTheVisitorComeFirst(): void
    {
        $toulouse = new City()->setLatitude(43.60426)->setLongitude(1.44367);

        $near = $this->repository->createSearchQuery(new SearchEvent()->setTerm('jazz')->setNear($toulouse))->toArray()['query']['bool']['must'][0];
        $anywhere = $this->repository->createSearchQuery(new SearchEvent()->setTerm('jazz'))->toArray()['query']['bool']['must'][0];

        self::assertEquals([
            'gauss' => ['place.city.location' => ['origin' => '43.604260,1.443670', 'scale' => '30km', 'offset' => '10km', 'decay' => 0.5]],
            'weight' => 2.0,
            // A missing location scores as the closest
            'filter' => ['exists' => ['field' => 'place.city.location']],
        ], $near['function_score']['functions'][1]);
        self::assertSame(['weight' => 1.0], $near['function_score']['functions'][0]);
        self::assertSame('multiply', $near['function_score']['boost_mode']);
        self::assertSame('jazz', $this->keywordsOf($anywhere));
    }

    /**
     * place.country.id is a keyword holding the code as stored ("FR"), not lowercased.
     */
    public function testACountryPageListsTheEventsOfTheCountryByItsCode(): void
    {
        $search = new SearchEvent()->setLocation(new Location()->setCountry(new Country()->setId('FR')));

        $filters = $this->repository->createSearchQuery($search)->toArray()['query']['bool']['filter'];

        self::assertSame(['term' => ['place.country.id' => 'FR']], $filters[0]);
    }

    /**
     * The hits are loaded from the database by their _id: the document itself is never read, the highlights of the
     * autocomplete included.
     */
    public function testTheHitsComeWithoutTheirDocument(): void
    {
        self::assertFalse($this->repository->createSearchQuery(new SearchEvent())->toArray()['_source']);
        self::assertFalse($this->repository->createSearchQuery(new SearchEvent()->setTerm('jazz'))->toArray()['_source']);

        $queries = [];
        $finder = $this->createStub(PaginatedFinderInterface::class);
        $finder->method('createHybridPaginatorAdapter')->willReturnCallback(function (Query $query) use (&$queries): PaginatorAdapterInterface {
            $queries[] = $query->toArray();

            return $this->createStub(PaginatorAdapterInterface::class);
        });
        new EventElasticaRepository($finder)->findWithHighlightsPaginated('jazz');

        self::assertFalse($queries[0]['_source']);
        self::assertSame(['name', 'place.name'], array_keys($queries[0]['highlight']['fields']));
    }

    /**
     * The header search suggests the events still to come, as the agenda lists them, never those long over, by
     * relevance then by date.
     */
    public function testTheHeaderSearchSuggestsTheEventsStillToCome(): void
    {
        $query = $this->headerQuery('marché de noël');

        self::assertSame('marché de noël', $this->keywordsOf($query['query']['bool']['must'][0]));
        self::assertEquals([['nested' => [
            'path' => 'sessions',
            'query' => ['bool' => ['filter' => [['range' => ['sessions.endAt' => ['gte' => AppCalendar::get()->today()->format('Y-m-d')]]]]]],
        ]]], $query['query']['bool']['filter']);
        self::assertSame(['_score' => ['order' => 'desc']], $query['sort'][0]);
        self::assertSame(['sessions.endAt'], array_keys($query['sort'][1]));
    }

    /**
     * The visitor is still typing: the last word may be the beginning of one ("orel" for Orelsan), found in the names
     * cut into their beginnings. Around the city of the page first, as the search page.
     */
    public function testTheHeaderSearchFindsAWordFromItsBeginning(): void
    {
        $prefixes = array_values(array_filter(
            $this->headerQuery('orel')['query']['bool']['must'][0]['dis_max']['queries'],
            static fn (array $clause): bool => \in_array('name.autocomplete^5', $clause['multi_match']['fields'] ?? [], true),
        ));
        self::assertCount(1, $prefixes);
        self::assertSame(['name.autocomplete^5', 'place.name.autocomplete^3'], $prefixes[0]['multi_match']['fields']);

        $near = $this->headerQuery('orel', new City()->setLatitude(43.60426)->setLongitude(1.44367));
        self::assertArrayHasKey('function_score', $near['query']['bool']['must'][0]);
        // The events around the city come first, whatever the words weigh
        self::assertEquals([
            'filter' => ['geo_distance' => ['place.city.location' => '43.604260,1.443670', 'distance' => '30km']],
            'weight' => 100.0,
        ], $near['query']['bool']['must'][0]['function_score']['functions'][2]);
    }

    /**
     * @return array<string, mixed>
     */
    private function headerQuery(string $keywords, ?City $near = null): array
    {
        $queries = [];
        $finder = $this->createStub(PaginatedFinderInterface::class);
        $finder->method('createHybridPaginatorAdapter')->willReturnCallback(function (Query $query) use (&$queries): PaginatorAdapterInterface {
            $queries[] = $query->toArray();

            return $this->createStub(PaginatorAdapterInterface::class);
        });
        new EventElasticaRepository($finder)->findWithHighlightsPaginated($keywords, $near);

        return $queries[0];
    }

    /**
     * The clause the page of a category filters its events with.
     *
     * @return array<string, mixed>
     */
    private function typeFilterOf(Category $type): array
    {
        // After the window of the dates, which every search has
        return $this->repository->createSearchQuery(new SearchEvent()->setCategory($type))->toArray()['query']['bool']['filter'][1];
    }

    /**
     * The events a member's event may repeat: on one of its dates, around its place, sharing a word of its name. The
     * names are judged afterwards (DuplicateEventFinder).
     */
    public function testTheDuplicateCandidatesShareADateAPlaceAndAWord(): void
    {
        $search = new DuplicateSearch(
            'Orelsan au Zénith',
            [
                new DateRange(new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10')),
                new DateRange(new DateTimeImmutable('2026-10-12'), new DateTimeImmutable('2026-10-13')),
            ],
            latitude: 43.6,
            longitude: 1.44,
            excluded: 42,
        );

        $query = $this->repository->createDuplicateCandidatesQuery($search, 20)->toArray();

        self::assertSame(20, $query['size']);
        self::assertFalse($query['_source'], 'Loaded from the database by their ids');
        $bool = $query['query']['bool'];
        self::assertSame(['query' => 'Orelsan au Zénith', 'fields' => ['name', 'name.heavy'], 'analyzer' => 'french_search', 'operator' => 'or'], $bool['must'][0]['multi_match']);
        self::assertEquals(['nested' => ['path' => 'sessions', 'query' => ['bool' => ['minimum_should_match' => 1, 'should' => [
            ['bool' => ['filter' => [
                ['range' => ['sessions.endAt' => ['gte' => '2026-10-10']]],
                ['range' => ['sessions.startAt' => ['lte' => '2026-10-10']]],
            ]]],
            ['bool' => ['filter' => [
                ['range' => ['sessions.endAt' => ['gte' => '2026-10-12']]],
                ['range' => ['sessions.startAt' => ['lte' => '2026-10-13']]],
            ]]],
        ]]]]], $bool['filter'][0], 'A session overlapping one of the dates');
        self::assertEquals(['geo_distance' => ['place.city.location' => ['lat' => 43.6, 'lon' => 1.44], 'distance' => '15km']], $bool['filter'][1]);
        self::assertEquals([['ids' => ['values' => ['42']]]], $bool['must_not'], 'Not the event itself, a draft about to be published');
    }

    public function testWithoutCoordinatesTheDuplicateCandidatesAreInTheCity(): void
    {
        $search = new DuplicateSearch('Orelsan', [new DateRange(new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10'))], postalCode: '31000', cityName: 'Saint-Orens-de-Gameville');

        $bool = $this->repository->createDuplicateCandidatesQuery($search, 20)->toArray()['query']['bool'];

        self::assertEquals(['bool' => ['minimum_should_match' => 1, 'should' => [
            ['match' => ['place.cityPostalCode' => '31000']],
            ['match' => ['place.cityName' => ['query' => 'Saint-Orens-de-Gameville', 'operator' => 'and']]],
        ]]], $bool['filter'][1]);
        self::assertArrayNotHasKey('must_not', $bool);
    }

    /**
     * The clauses of the keywords of a search page (createKeywordsQuery()), by the fields they read.
     *
     * @return array<string, array<string, mixed>>
     */
    private function keywordClauses(string $keywords): array
    {
        $clauses = [];
        foreach ($this->repository->createSearchQuery(new SearchEvent()->setTerm($keywords))->toArray()['query']['bool']['must'][0]['dis_max']['queries'] as $clause) {
            $fields = $clause['multi_match']['fields'] ?? ['themes.name'];
            $clauses[$fields[0]] = $clause;
        }

        return $clauses;
    }

    /**
     * The words a keywords clause (createKeywordsQuery()) searches, null for another clause.
     *
     * @param array<string, mixed> $clause
     */
    private function keywordsOf(array $clause): ?string
    {
        return $clause['dis_max']['queries'][0]['multi_match']['query'] ?? null;
    }
}
