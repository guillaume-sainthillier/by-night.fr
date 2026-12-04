<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Controller;

use App\Entity\Place;
use App\Factory\CityFactory;
use App\Factory\PlaceFactory;
use App\Tests\AppWebTestCase;
use App\Tests\Controller\Location\StubsAgendaSearch;
use Symfony\Component\HttpFoundation\Response;

/**
 * Elasticsearch refuses pages past its result window: they are answered without querying it.
 */
final class SearchControllerTest extends AppWebTestCase
{
    use StubsAgendaSearch;

    /**
     * The header sends the city of its page (data-city): the search page keeps it for the next search.
     */
    public function testTheSearchPageKeepsTheCityItCameFrom(): void
    {
        $client = self::createClient();
        CityFactory::createOne(['slug' => 'toulouse']);
        $this->stubAgendaSearch();

        $client->request('GET', '/recherche/?q=jazz&type=evenements&city=toulouse');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form input[type="hidden"][name="city"][value="toulouse"]');
    }

    /**
     * A slug sent before its city was renamed or merged names no city: the search goes on without one.
     */
    public function testAnUnknownCityIsLeftOut(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();

        $client->request('GET', '/recherche/?q=jazz&type=evenements&city=atlantide');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form input[name="city"]');
    }

    /**
     * Nothing found among the events: other words, or the whole site.
     */
    public function testASearchWithoutResultSaysSoWithADrawing(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();

        $client->request('GET', '/recherche/?q=jazz&type=evenements');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.empty h2.empty-title', 'Aucune sortie trouvée');
        self::assertSelectorExists('.empty-img img.illustration[src*="/illustrations/no-results."]');
        self::assertSelectorExists('.empty-action a[href="/recherche/?q=jazz"]');
    }

    /**
     * "Bar à Ongles de Lattes" found nothing: the venue's only events were years old, and the search listed only the
     * events to come. A venue is found by its name, and its page says it has nothing to come.
     */
    public function testAVenueWithoutEventsToComeIsFound(): void
    {
        $client = self::createClient();
        $place = $this->barAOngles();
        $this->stubAgendaSearch(places: [$place]);

        $client->request('GET', '/recherche/?q=Bar+%C3%A0+Ongles+de+Lattes&type=lieux');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h2', '1 lieu trouvé');
        self::assertSelectorExists('.list-group-item a[href="/lattes/agenda/sortir-a/le-bar-a-ongles-by-v-lattes"]');
        self::assertSelectorTextContains('.list-group-item', 'Cc Grand Sud, Route De Carnon, 34970 Lattes');
        self::assertSelectorTextContains('.list-group-item', 'Aucune sortie à venir');
        self::assertSelectorExists('select#type option[value="lieux"][selected]');
    }

    /**
     * Searching the whole site lists the venues found after the events.
     */
    public function testTheWholeSiteSearchListsTheVenues(): void
    {
        $client = self::createClient();
        $place = $this->barAOngles();
        $this->stubAgendaSearch(places: [$place]);

        $client->request('GET', '/recherche/?q=Bar+Ongles+Lattes');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h2', '1 résultat trouvé');
        self::assertSelectorTextContains('h3', 'Lieu');
        self::assertSelectorExists('.list-group-item a[href="/lattes/agenda/sortir-a/le-bar-a-ongles-by-v-lattes"]');
    }

    public function testASearchPagePastTheResultWindowIsNotFound(): void
    {
        $client = self::createClient();

        $client->request('GET', '/recherche/?q=concert&page=501');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnApiSearchPagePastTheResultWindowIsEmpty(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/search?q=concert&page=5000', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testAnApiAutocompletePagePastTheResultWindowIsEmpty(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/cities?q=toul&page=5000', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    private function barAOngles(): Place
    {
        $lattes = CityFactory::createOne(['name' => 'Lattes', 'slug' => 'lattes']);

        return PlaceFactory::createOne([
            'name' => 'Le Bar À Ongles By V Lattes',
            'slug' => 'le-bar-a-ongles-by-v-lattes',
            'street' => 'Cc Grand Sud, Route De Carnon',
            'cityName' => 'Lattes',
            'cityPostalCode' => '34970',
            'city' => $lattes,
            'country' => $lattes->getCountry(),
        ]);
    }
}
