<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Controller\Location;

use App\Cdn\AgendaPageCache;
use App\Factory\CityFactory;
use App\Factory\CountryFactory;
use App\Factory\EventFactory;
use App\Factory\PlaceFactory;
use App\Tests\AppWebTestCase;
use App\Tests\Stats\CountsUpcomingEvents;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

use function Zenstruck\Foundry\Persistence\refresh;

/**
 * The page of a location: its agenda, introduced by its copy, its universes, its busiest cities and its neighbours.
 */
final class LocationPageTest extends AppWebTestCase
{
    use CountsUpcomingEvents;
    use StubsAgendaSearch;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLocationPages(): iterable
    {
        yield 'country' => ['/france', 'en France'];
        yield 'city' => ['/toulouse', 'à Toulouse'];
    }

    #[DataProvider('provideLocationPages')]
    public function testTheLocationPageCountsItsPublishedUpcomingEvents(string $url, string $atName): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        $toulouse = CityFactory::toulouse()->create();
        $place = PlaceFactory::createOne(['city' => $toulouse, 'country' => $toulouse->getCountry()]);
        $belgium = CountryFactory::belgium()->create();
        $brussels = CityFactory::createOne(['name' => 'Bruxelles', 'country' => $belgium]);
        $belgianPlace = PlaceFactory::createOne(['city' => $brussels, 'country' => $belgium]);
        $tomorrow = new DateTimeImmutable('tomorrow');

        $popular = EventFactory::new()->withDates($tomorrow)->create(['name' => 'Popular tomorrow', 'place' => $place]);
        EventFactory::new()->withDates($tomorrow)->create(['name' => 'Quiet tomorrow', 'place' => $place]);
        EventFactory::new()->withDates(new DateTimeImmutable('+2 days'))->create(['name' => 'In two days', 'place' => $place]);
        EventFactory::new()->withDates(new DateTimeImmutable('-10 days'))->create(['name' => 'Past', 'place' => $place]);
        EventFactory::new()->withDates($tomorrow)->create(['name' => 'Draft', 'place' => $place, 'draft' => true]);
        EventFactory::new()->withDates($tomorrow)->create(['name' => 'Duplicate', 'place' => $place, 'duplicateOf' => $popular]);
        EventFactory::new()->withDates($tomorrow)->create(['name' => 'Brussels', 'place' => $belgianPlace]);
        self::counter()->refresh();
        // The counter writes the counts by query: the page reads them from the entities already loaded
        $france = $toulouse->getCountry();
        refresh($toulouse);
        refresh($france);

        $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.hero-location h1', 'Que faire ' . $atName . "\u{a0}? Concerts, expos & soirées");
        self::assertSelectorTextSame('#upcoming-count', '3 sorties à venir');
    }

    /**
     * The header search starts from the city of the page: its suggestions, its results and its search page favour the
     * events around it.
     */
    public function testTheHeaderSearchStartsFromTheCityOfThePage(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        $client->request('GET', '/toulouse');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#autocomplete[data-city="toulouse"]');
    }

    public function testACountryWithFewCitiesRanksNone(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        $monaco = CountryFactory::createOne(['id' => 'MC', 'name' => 'Monaco', 'displayName' => 'Monaco', 'atDisplayName' => 'à Monaco']);
        $city = CityFactory::createOne(['name' => 'Monaco', 'country' => $monaco]);
        $place = PlaceFactory::createOne(['name' => 'Grimaldi Forum', 'city' => $city, 'country' => $monaco]);
        EventFactory::new()->withDates(new DateTimeImmutable('tomorrow'))->create(['place' => $place]);
        self::counter()->refresh();

        $client->request('GET', '/monaco');

        self::assertResponseIsSuccessful();
        // Its busiest venues are the ones of the filters of its agenda
        self::assertSelectorNotExists('#cities');
    }

    public function testACountryWithSeveralCitiesShowsTheBusiest(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        $france = CountryFactory::france()->create();
        foreach (['Lyon' => 3, 'Nantes' => 1, 'Lille' => 2] as $name => $events) {
            $place = PlaceFactory::createOne(['city' => CityFactory::createOne(['name' => $name, 'country' => $france]), 'country' => $france]);
            EventFactory::new()->withDates(new DateTimeImmutable('tomorrow'))->many($events)->create(['place' => $place]);
        }
        self::counter()->refresh();

        $crawler = $client->request('GET', '/france');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#cities h2', 'Les villes les plus animées');
        self::assertSame(['Lyon', 'Lille', 'Nantes'], $crawler->filter('#cities .card-title')->each(static fn ($title): string => trim($title->text())));
    }

    public function testACountryListsTheOtherCountriesWithTheCardsOfTheHomePage(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        $cities = ['FR' => ['Toulouse' => 1], 'BE' => ['Bruxelles' => 3, 'Liège' => 1], 'CH' => ['Genève' => 1]];
        foreach ([CountryFactory::france()->create(), CountryFactory::belgium()->create(), CountryFactory::switzerland()->create()] as $country) {
            foreach ($cities[$country->getId()] as $name => $events) {
                $place = PlaceFactory::createOne(['city' => CityFactory::createOne(['name' => $name, 'country' => $country]), 'country' => $country]);
                EventFactory::new()->withDates(new DateTimeImmutable('tomorrow'))->many($events)->create(['place' => $place]);
            }
        }
        self::counter()->refresh();

        $crawler = $client->request('GET', '/france');

        self::assertResponseIsSuccessful();
        self::assertSame(['Belgique', 'Suisse'], $crawler->filter('#neighbours h3')->each(static fn ($title): string => trim($title->text())));
        // The busiest gets the big card, with its cities
        self::assertSelectorTextSame('#neighbours .card-lg h3', 'Belgique');
        self::assertSelectorTextContains('#neighbours .card-lg p', 'De Bruxelles à Liège');
        // The next one sits beside it, at its own height when alone
        self::assertSelectorTextSame('#neighbours .col-lg-4 > a.card.h-auto:not(.flex-fill) h3', 'Suisse');
    }

    public function testACityLinksTheTownsNextDoor(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        $france = CountryFactory::france()->create();
        // Five busier cities beyond 30 km, the neighbours, then a town next door with one event
        $cities = [
            'Aix-en-Provence' => [43.5297, 5.4474, 1],
            'Toulon' => [43.1242, 5.9280, 2],
            'Avignon' => [43.9493, 4.8055, 2],
            'Arles' => [43.6766, 4.6278, 2],
            'Apt' => [43.8760, 5.3960, 2],
            'Manosque' => [43.8336, 5.7839, 2],
            'Bouc-Bel-Air' => [43.4522, 5.4144, 1],
        ];
        foreach ($cities as $name => [$latitude, $longitude, $events]) {
            $city = CityFactory::createOne(['name' => $name, 'latitude' => $latitude, 'longitude' => $longitude, 'country' => $france]);
            EventFactory::new()->withDates(new DateTimeImmutable('tomorrow'))->many($events)->create(['place' => PlaceFactory::createOne(['city' => $city, 'country' => $france])]);
        }
        self::counter()->refresh();

        $crawler = $client->request('GET', '/aix-en-provence');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#neighbours h3.h4', "Tout près d'Aix-en-Provence");
        self::assertSame(['Bouc-Bel-Air'], $crawler->filter('#neighbours .btn-chip')->each(static fn ($chip): string => trim($chip->text())));
        self::assertSelectorExists('#neighbours .btn-chip[href="/bouc-bel-air"]');
    }

    #[DataProvider('provideLocationAgendas')]
    public function testTheUniversesLeadToTheAgendasOfTheLocation(string $url, string $agenda): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        $crawler = $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSame(
            [$agenda . '/sortir/concert', $agenda . '/sortir/spectacle', $agenda . '/sortir/exposition', $agenda . '/sortir/famille', $agenda . '/sortir/etudiant'],
            $crawler->filter('#univers a')->each(static fn ($link): ?string => $link->attr('href')),
        );
    }

    /**
     * The counts of the agenda's type filters, which the type pages list: the location's, its area around included.
     */
    #[DataProvider('provideLocationPages')]
    public function testTheUniversesCountTheEventsToComeOfEachType(string $url, string $atName): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch(['types' => ['types' => ['buckets' => [
            'all' => ['doc_count' => 4],
            'concert' => ['doc_count' => 3],
            'show' => ['doc_count' => 0],
            'exhibition' => ['doc_count' => 0],
            'family' => ['doc_count' => 1],
            'student' => ['doc_count' => 0],
        ]]]]);
        CityFactory::toulouse()->create();

        $crawler = $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        // A type without any event names its page instead
        self::assertSame(
            ['3 concerts ' . $atName, 'Spectacles ' . $atName, 'Les expos ' . $atName, '1 sortie en famille ' . $atName, 'Soirées étudiantes ' . $atName],
            $crawler->filter('#univers .card-body > div:last-child > span')->each(static fn ($meta): string => trim($meta->text())),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLocationAgendas(): iterable
    {
        yield 'country' => ['/france', '/france/agenda'];
        yield 'city' => ['/toulouse', '/toulouse/agenda'];
    }

    #[DataProvider('provideLocationAgendas')]
    public function testTheFormerAgendaRedirectsToTheLocationPageWithItsFiltersAndItsPage(string $url, string $agenda): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        $client->request('GET', $agenda);
        self::assertResponseRedirects($url, Response::HTTP_MOVED_PERMANENTLY);

        $client->request('GET', $agenda . '/3?term=jazz&when=this_weekend');
        self::assertResponseRedirects($url . '/3?term=jazz&when=this_weekend', Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLocationTags(): iterable
    {
        yield 'country' => ['/france', 'agenda,agenda-country-fr'];
        // Toulouse is (43.60, 1.44): the cells around it, 25 km away
        yield 'city' => ['/toulouse', 'agenda,agenda-city-1,agenda-area-173_4,agenda-area-173_5,agenda-area-173_6,agenda-area-173_7,agenda-area-174_4,agenda-area-174_5,agenda-area-174_6,agenda-area-174_7,agenda-area-175_4,agenda-area-175_5,agenda-area-175_6,agenda-area-175_7'];
    }

    #[DataProvider('provideLocationTags')]
    public function testTheAgendaStaysCachedUntilMidnightAndIsPurgedByTheEventsItMayList(string $url, string $tags): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Tag', $tags);
        $agendaPageCache = self::getContainer()->get(AgendaPageCache::class);
        self::assertInstanceOf(AgendaPageCache::class, $agendaPageCache);
        self::assertEqualsWithDelta($agendaPageCache->sharedMaxAge(), $client->getResponse()->getMaxAge(), 2);
    }

    public function testARedirectOfTheAgendaStaysCachedTenMinutesWithoutTags(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        // A period has a single URL: its page
        $client->request('GET', '/toulouse?when=this_weekend');

        self::assertResponseRedirects('/toulouse/ce-week-end', Response::HTTP_MOVED_PERMANENTLY);
        self::assertSame(600, $client->getResponse()->getMaxAge());
        self::assertResponseNotHasHeader('Cache-Tag');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLocationUrls(): iterable
    {
        yield 'country' => ['/france'];
        yield 'city' => ['/toulouse'];
    }

    #[DataProvider('provideLocationUrls')]
    public function testTheTrailingSlashRedirectsToTheLocationPage(string $url): void
    {
        $client = self::createClient();
        CityFactory::toulouse()->create();

        $client->request('GET', $url . '/?when=this_weekend');

        self::assertResponseRedirects('https://by-night.test' . $url . '?when=this_weekend', Response::HTTP_MOVED_PERMANENTLY);
    }

    public function testThePagesWhosePathEndsWithASlashAreNoLocations(): void
    {
        $client = self::createClient();

        // Without its slash, the search page is still found, not taken for a city: the router tries the static routes
        // first, and redirects to the one the slash alone sets apart
        $client->request('GET', '/recherche');

        self::assertResponseRedirects('https://by-night.test/recherche/', Response::HTTP_MOVED_PERMANENTLY);
    }

    public function testAFilterLeavesTheIntroductionOutForTheAgenda(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        $client->request('GET', '/toulouse?term=jazz');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.hero-location');
        self::assertSelectorNotExists('#univers');
        self::assertSelectorTextSame('h1', "Que faire à Toulouse\u{a0}?");
    }

    public function testTheLocationPageIsTheParentOfItsAgendas(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        $crawler = $client->request('GET', '/toulouse/agenda/sortir/concert');

        self::assertResponseIsSuccessful();
        // The type page is the current one: the last link is the location, with no agenda in between
        $links = $crawler->filter('.breadcrumb a')->each(static fn ($link): string => (string) parse_url((string) $link->attr('href'), \PHP_URL_PATH));
        self::assertSame('/toulouse', end($links));
        self::assertNotContains('/toulouse/agenda', $links);
    }

    public function testTheDateShortcutsHeadTheAgendaAndThePhoneFiltersWithTheirCounts(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch($this->dateCounts(['anytime' => 9, 'today' => 1, 'tomorrow' => 2, 'this_weekend' => 5, 'this_week' => 6, 'this_month' => 8]));
        CityFactory::toulouse()->create();

        $crawler = $client->request('GET', '/toulouse');

        self::assertResponseIsSuccessful();
        // Above the events, which a phone shows before its filters; in the phone's filters panel too
        self::assertSelectorNotExists('#agenda-filters #agenda-dates');
        self::assertSelectorCount(6, '#agenda-filters [role="group"][aria-label="Dates"] a');
        self::assertSame(
            ['Tous les jours 9', "Aujourd'hui 1", 'Demain 2', 'Ce week-end 5', 'Cette semaine 6', 'Ce mois 8'],
            $crawler->filter('#agenda-dates a')->each(static fn ($chip): string => preg_replace('/\s+/', ' ', trim($chip->text()))),
        );
        self::assertSelectorTextContains('#agenda-dates .btn-chip.active', 'Tous les jours');
        self::assertSelectorExists('#agenda-dates a[href="/toulouse?when=tomorrow"]');
    }

    public function testAnEmptyPeriodSuggestsTheOtherDatesThatHaveEvents(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch($this->dateCounts(['anytime' => 9, 'today' => 0, 'tomorrow' => 0, 'this_weekend' => 5, 'this_week' => 6, 'this_month' => 8]));
        CityFactory::toulouse()->create();

        $crawler = $client->request('GET', '/toulouse/ce-soir?term=jazz');

        self::assertResponseIsSuccessful();
        // The closest first, "Tous les jours" last, none for the period on show or for a period as empty, each keeping
        // the other filters
        self::assertSame(
            [['Ce week-end 5', '/toulouse/ce-week-end?term=jazz'], ['Cette semaine 6', '/toulouse?term=jazz&when=this_week'], ['Ce mois 8', '/toulouse?term=jazz&when=this_month'], ['Tous les jours 9', '/toulouse?term=jazz']],
            $crawler->filter('#agenda-wider a')->each(static fn ($chip): array => [preg_replace('/\s+/', ' ', trim($chip->text())), $chip->attr('href')]),
        );
    }

    public function testAPeriodShortcutGetsNoChipOfItsOwnAmongTheActiveFilters(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        $client->request('GET', '/toulouse/ce-week-end?term=jazz');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#agenda-dates .btn-chip.active', 'Ce week-end');
        self::assertSelectorCount(1, '.btn-chip[title="Retirer ce filtre"]', 'Only the keywords: the date shortcuts show the period');
    }

    public function testThePhoneFiltersApplyFromTheBarAtTheirBottom(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        $client->request('GET', '/toulouse?term=jazz');

        self::assertResponseIsSuccessful();
        // The bar's button sends the search form; it counts the events on show until a field changes (pages/agenda.js)
        self::assertSelectorTextSame('#agenda-filters .agenda-filters-bar button[form="search-form"][data-filters-submit]', 'Voir les résultats');
        self::assertSelectorExists('#agenda-filters .agenda-filters-bar a[href="/toulouse"]', 'Réinitialiser, with a filter on');
    }

    public function testThePhoneFiltersOfferNoResetWithoutAFilter(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        $client->request('GET', '/toulouse');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#agenda-filters .agenda-filters-bar [data-filters-submit]');
        self::assertSelectorNotExists('#agenda-filters .agenda-filters-bar a');
    }

    /**
     * The "dates" aggregation of the agenda's facets (EventElasticaRepository::getFacets()).
     *
     * @param array<string, int> $counts the events of each date window, by its name ("today", "this_weekend"…)
     *
     * @return array<string, mixed>
     */
    private function dateCounts(array $counts): array
    {
        return ['dates' => ['windows' => ['buckets' => array_map(static fn (int $count): array => ['doc_count' => $count], $counts)]]];
    }
}
