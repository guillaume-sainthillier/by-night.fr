<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Controller\Location;

use App\Cdn\EventPageCache;
use App\Entity\Event;
use App\Entity\Place;
use App\Factory\CityFactory;
use App\Factory\EventFactory;
use App\Factory\PartnerOfferFactory;
use App\Factory\PlaceFactory;
use App\Tests\AppWebTestCase;
use DateTimeImmutable;
use Vich\UploaderBundle\Entity\File as EmbeddedFile;

/**
 * The affiliate partners that sell no dated event (PartnerOffer), on the pages of their cities, venues and events.
 */
final class PartnerOffersTest extends AppWebTestCase
{
    use StubsAgendaSearch;

    public function testTheFirstPageOfACityShowsItsOffers(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        $toulouse = CityFactory::toulouse()->create();
        PartnerOfferFactory::createOne(['name' => 'Toulouse Croisières', 'url' => 'https://action.metaffiliation.com/trk.php?mclic=P1', 'cities' => [$toulouse]]);

        $client->request('GET', '/toulouse');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#la-selection h2', 'À faire aussi à Toulouse');
        // Every paid link says so, as the ticket box does (loi n° 2023-451)
        self::assertSelectorTextContains('#la-selection', 'Lien affilié');
        self::assertSelectorExists('#la-selection a[href="https://action.metaffiliation.com/trk.php?mclic=P1"][rel="sponsored"][data-analytics-event="partner-click"][data-analytics-partner="Toulouse Croisières"]');
    }

    public function testAnOfferWithAPhotoShowsItAcrossTheTopOfItsCardAndOneWithoutItsCategoryIcon(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        $toulouse = CityFactory::toulouse()->create();
        $photo = new EmbeddedFile();
        $photo->setName('2026/12/01/croisiere.jpg');
        PartnerOfferFactory::createOne(['name' => 'Toulouse Croisières', 'cities' => [$toulouse], 'image' => $photo, 'priority' => 10]);
        PartnerOfferFactory::createOne(['name' => 'Cité de l\'espace', 'cities' => [$toulouse]]);

        $crawler = $client->request('GET', '/toulouse');

        self::assertResponseIsSuccessful();
        $cards = $crawler->filter('#la-selection a.card');
        self::assertCount(1, $cards->eq(0)->filter('.card-img-container img[alt="Toulouse Croisières"]'));
        self::assertCount(0, $cards->eq(0)->filter('.avatar'));
        self::assertCount(0, $cards->eq(1)->filter('.card-img-container'));
        self::assertCount(1, $cards->eq(1)->filter('.avatar'));
    }

    public function testACityWithoutOffersShowsNoSection(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        CityFactory::toulouse()->create();

        $client->request('GET', '/toulouse');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#la-selection');
    }

    public function testACountryPageShowsNoOffers(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        $toulouse = CityFactory::toulouse()->create();
        PartnerOfferFactory::createOne(['name' => 'TheFork', 'country' => $toulouse->getCountry()]);

        $client->request('GET', '/france');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#la-selection');
    }

    public function testAVenueShowsItsOwnOfferFirst(): void
    {
        $client = self::createClient();
        $this->stubAgendaSearch();
        $venue = $this->createVenue();
        PartnerOfferFactory::createOne(['name' => 'Toulouse Croisières', 'cities' => [$venue->getCity()], 'priority' => 10]);
        PartnerOfferFactory::createOne(['name' => "Cité de l'espace", 'places' => [$venue]]);

        $crawler = $client->request('GET', '/toulouse/agenda/sortir-a/' . $venue->getSlug());

        self::assertResponseIsSuccessful();
        self::assertSame(["Cité de l'espace", 'Toulouse Croisières'], $crawler->filter('.partner-offers .card-title')->each(static fn ($title): string => $title->text()));
    }

    public function testAnEventPageShowsTheOffersOfItsVenueAndIsPurgedWithThem(): void
    {
        $client = self::createClient();
        $venue = $this->createVenue();
        PartnerOfferFactory::createOne(['name' => "Cité de l'espace", 'places' => [$venue]]);
        $event = $this->createEvent($venue);

        $client->request('GET', $this->getEventUrl($event));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#la-selection .card-title', "Cité de l'espace");
        self::assertStringContainsString(EventPageCache::PARTNER_OFFERS_TAG, (string) $client->getResponse()->headers->get('Cache-Tag'));
    }

    public function testAnEventBookedOnAPartnersSiteGoesThroughItsTrackedLinkAndShowsTheOtherOffers(): void
    {
        $client = self::createClient();
        $venue = $this->createVenue();
        PartnerOfferFactory::createOne([
            'name' => "Cité de l'espace",
            'url' => 'https://action.metaffiliation.com/trk.php?mclic=P7',
            'hosts' => ['cite-espace.com'],
            'places' => [$venue],
        ]);
        PartnerOfferFactory::createOne(['name' => 'Toulouse Croisières', 'cities' => [$venue->getCity()]]);
        $event = $this->createEvent($venue, ['ticketUrl' => 'https://billetterie.cite-espace.com/nuit']);

        $client->request('GET', $this->getEventUrl($event));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#event-tickets a[href="https://action.metaffiliation.com/trk.php?mclic=P7&redir=https%3A%2F%2Fbilletterie.cite-espace.com%2Fnuit"][rel="sponsored"][data-analytics-seller="Cité de l\'espace"]');
        self::assertSelectorTextContains('#event-tickets', 'Lien affilié');
        // Its booking button already leads there
        self::assertSelectorTextSame('#la-selection .card-title', 'Toulouse Croisières');
        self::assertStringContainsString(EventPageCache::PARTNER_OFFERS_TAG, (string) $client->getResponse()->headers->get('Cache-Tag'));
    }

    public function testAnEventPageWithoutOffersIsNotPurgedWithThem(): void
    {
        $client = self::createClient();
        $event = $this->createEvent($this->createVenue());

        $client->request('GET', $this->getEventUrl($event));

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#la-selection');
        self::assertStringNotContainsString(EventPageCache::PARTNER_OFFERS_TAG, (string) $client->getResponse()->headers->get('Cache-Tag'));
    }

    private function createVenue(): Place
    {
        $toulouse = CityFactory::toulouse()->create();

        return PlaceFactory::createOne(['name' => "Cité de l'espace", 'city' => $toulouse, 'country' => $toulouse->getCountry()]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createEvent(Place $venue, array $attributes = []): Event
    {
        return EventFactory::new()->withDates(new DateTimeImmutable('tomorrow'))->create(['name' => 'Nuit des étoiles', 'place' => $venue, ...$attributes]);
    }

    private function getEventUrl(Event $event): string
    {
        return \sprintf('/%s/soiree/%s--%d', $event->getLocationSlug(), $event->getSlug(), $event->getId());
    }
}
