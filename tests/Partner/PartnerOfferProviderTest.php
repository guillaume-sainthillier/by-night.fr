<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Partner;

use App\Entity\City;
use App\Entity\PartnerOffer;
use App\Entity\Place;
use App\Enum\Category;
use App\Factory\CityFactory;
use App\Factory\CountryFactory;
use App\Factory\EventFactory;
use App\Factory\PartnerOfferFactory;
use App\Factory\PlaceFactory;
use App\Partner\PartnerOfferProvider;
use App\Tests\AppKernelTestCase;
use DateTimeImmutable;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class PartnerOfferProviderTest extends AppKernelTestCase
{
    use ClockSensitiveTrait;

    private City $paris;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-12-01 10:00');
        $this->paris = CityFactory::createOne([
            'name' => 'Paris',
            'latitude' => 48.8566,
            'longitude' => 2.3522,
            'country' => CountryFactory::france(),
        ]);
    }

    public function testACityGetsItsOwnOffersTheHigherPriorityFirst(): void
    {
        PartnerOfferFactory::createOne(['name' => 'Tootbus', 'cities' => [$this->paris]]);
        PartnerOfferFactory::createOne(['name' => 'Paris Seine', 'cities' => [$this->paris], 'priority' => 10]);
        PartnerOfferFactory::createOne(['name' => 'Nausicaá', 'cities' => [$this->createBoulogne()]]);

        self::assertSame(['Paris Seine', 'Tootbus'], $this->getNames($this->getProvider()->getForCity($this->paris)));
    }

    public function testTheCitiesAroundGetTheOffersWithinTheirRadius(): void
    {
        // Saint-Denis lies 9 km from Paris, Boulogne-sur-Mer 200 km
        $saintDenis = CityFactory::createOne(['name' => 'Saint-Denis', 'latitude' => 48.9362, 'longitude' => 2.3574, 'country' => $this->paris->getCountry()]);
        PartnerOfferFactory::createOne(['name' => 'Parc Astérix', 'cities' => [$this->paris], 'radius' => 30]);
        PartnerOfferFactory::createOne(['name' => 'Paris Seine', 'cities' => [$this->paris]]);

        self::assertSame(['Parc Astérix'], $this->getNames($this->getProvider()->getForCity($saintDenis)));
        self::assertSame([], $this->getProvider()->getForCity($this->createBoulogne()));
    }

    public function testACountryWideOfferComesAfterTheOffersOfTheCity(): void
    {
        PartnerOfferFactory::createOne(['name' => 'TheFork', 'country' => $this->paris->getCountry(), 'priority' => 100]);
        PartnerOfferFactory::createOne(['name' => 'Tootbus', 'cities' => [$this->paris]]);
        $brussels = CityFactory::createOne(['name' => 'Bruxelles', 'country' => CountryFactory::belgium()]);

        self::assertSame(['Tootbus', 'TheFork'], $this->getNames($this->getProvider()->getForCity($this->paris)));
        self::assertSame([], $this->getProvider()->getForCity($brussels));
    }

    public function testAVenueGetsItsOwnOfferFirstThenThoseOfItsCity(): void
    {
        $boulogne = $this->createBoulogne();
        $nausicaa = PlaceFactory::createOne(['name' => 'Nausicaá', 'city' => $boulogne, 'country' => $boulogne->getCountry()]);
        $otherVenue = PlaceFactory::createOne(['name' => 'Le Quai', 'city' => $boulogne, 'country' => $boulogne->getCountry()]);
        PartnerOfferFactory::createOne(['name' => "Côte d'Opale Tours", 'cities' => [$boulogne], 'priority' => 50]);
        PartnerOfferFactory::createOne(['name' => 'Nausicaá', 'places' => [$nausicaa]]);

        self::assertSame(['Nausicaá', "Côte d'Opale Tours"], $this->getNames($this->getProvider()->getForPlace($nausicaa)));
        self::assertSame(["Côte d'Opale Tours"], $this->getNames($this->getProvider()->getForPlace($otherVenue)));
    }

    public function testAnEventGetsTheOffersOfItsVenue(): void
    {
        $boulogne = $this->createBoulogne();
        $nausicaa = PlaceFactory::createOne(['name' => 'Nausicaá', 'city' => $boulogne, 'country' => $boulogne->getCountry()]);
        PartnerOfferFactory::createOne(['name' => 'Nausicaá', 'places' => [$nausicaa]]);
        $event = EventFactory::createOne(['place' => $nausicaa]);

        self::assertSame(['Nausicaá'], $this->getNames($this->getProvider()->getForEvent($event)));
    }

    public function testAnEventBookedThroughAPartnerShowsTheOthers(): void
    {
        $boulogne = $this->createBoulogne();
        $nausicaa = PlaceFactory::createOne(['name' => 'Nausicaá', 'city' => $boulogne, 'country' => $boulogne->getCountry()]);
        PartnerOfferFactory::createOne(['name' => 'Nausicaá', 'places' => [$nausicaa], 'hosts' => ['nausicaa.fr']]);
        PartnerOfferFactory::createOne(['name' => "Côte d'Opale Tours", 'cities' => [$boulogne]]);
        $event = EventFactory::createOne(['place' => $nausicaa]);

        self::assertSame(["Côte d'Opale Tours"], $this->getNames($this->getProvider()->getForEvent($event, ['https://www.nausicaa.fr/fr'])));
    }

    public function testAnEventGetsTheOffersMeantForItsCategoryRightAfterThoseOfItsVenue(): void
    {
        $venue = $this->createParisVenue();
        PartnerOfferFactory::createOne(['name' => 'Tootbus', 'cities' => [$this->paris], 'priority' => 50]);
        PartnerOfferFactory::createOne(['name' => 'TheFork', 'country' => $this->paris->getCountry(), 'eventCategories' => [Category::Food, Category::Concert]]);
        PartnerOfferFactory::createOne(['name' => 'Le Bataclan', 'places' => [$venue]]);
        $concert = EventFactory::createOne(['place' => $venue, 'category' => Category::Concert]);

        self::assertSame(['Le Bataclan', 'TheFork', 'Tootbus'], $this->getNames($this->getProvider()->getForEvent($concert)));
    }

    public function testAnOfferMeantForOtherCategoriesLeavesTheEvent(): void
    {
        $venue = $this->createParisVenue();
        PartnerOfferFactory::createOne(['name' => 'Tootbus', 'cities' => [$this->paris]]);
        PartnerOfferFactory::createOne(['name' => 'TheFork', 'country' => $this->paris->getCountry(), 'eventCategories' => [Category::Food, Category::Concert]]);
        $workshop = EventFactory::createOne(['place' => $venue, 'category' => Category::Workshop]);

        self::assertSame(['Tootbus'], $this->getNames($this->getProvider()->getForEvent($workshop)));
    }

    public function testAnEventOfNoCategoryKeepsEveryOfferInTheOrderOfTheirPlaces(): void
    {
        $venue = $this->createParisVenue();
        PartnerOfferFactory::createOne(['name' => 'TheFork', 'country' => $this->paris->getCountry(), 'eventCategories' => [Category::Concert], 'priority' => 100]);
        PartnerOfferFactory::createOne(['name' => 'Tootbus', 'cities' => [$this->paris]]);
        $event = EventFactory::createOne(['place' => $venue, 'category' => null]);

        self::assertSame(['Tootbus', 'TheFork'], $this->getNames($this->getProvider()->getForEvent($event)));
    }

    public function testTheCityAndVenuePagesIgnoreTheCategoriesOfEvents(): void
    {
        $venue = $this->createParisVenue();
        PartnerOfferFactory::createOne(['name' => 'TheFork', 'country' => $this->paris->getCountry(), 'eventCategories' => [Category::Concert]]);
        PartnerOfferFactory::createOne(['name' => 'Tootbus', 'cities' => [$this->paris]]);

        self::assertSame(['Tootbus', 'TheFork'], $this->getNames($this->getProvider()->getForCity($this->paris)));
        self::assertSame(['Tootbus', 'TheFork'], $this->getNames($this->getProvider()->getForPlace($venue)));
    }

    public function testALinkBelongsToThePartnerOfItsSiteTheHigherPriorityFirst(): void
    {
        PartnerOfferFactory::createOne(['name' => 'Nausicaá', 'hosts' => ['nausicaa.fr']]);
        PartnerOfferFactory::createOne(['name' => 'Nausicaá, Noël', 'hosts' => ['nausicaa.fr'], 'priority' => 5]);
        PartnerOfferFactory::createOne(['name' => 'Paused', 'hosts' => ['tootbus.com'], 'enabled' => false]);

        self::assertSame('Nausicaá, Noël', $this->getProvider()->getOwner('https://billetterie.nausicaa.fr/')?->getName());
        self::assertNull($this->getProvider()->getOwner('https://www.tootbus.com/fr/paris'));
        self::assertNull($this->getProvider()->getOwner('https://www.example.org/'));
    }

    public function testAnOfferSwitchedOffOrOutOfItsDatesIsShownNowhere(): void
    {
        PartnerOfferFactory::createOne(['name' => 'Paused', 'cities' => [$this->paris], 'enabled' => false]);
        PartnerOfferFactory::createOne(['name' => 'Ended', 'cities' => [$this->paris], 'endDate' => new DateTimeImmutable('2026-11-30')]);
        PartnerOfferFactory::createOne(['name' => 'To come', 'cities' => [$this->paris], 'startDate' => new DateTimeImmutable('2026-12-02')]);
        PartnerOfferFactory::createOne(['name' => 'Last day', 'cities' => [$this->paris], 'endDate' => new DateTimeImmutable('2026-12-01')]);

        self::assertSame(['Last day'], $this->getNames($this->getProvider()->getForCity($this->paris)));
    }

    public function testAPageShowsNoMoreThanTheLimit(): void
    {
        PartnerOfferFactory::createMany(5, ['cities' => [$this->paris]]);

        self::assertCount(PartnerOfferProvider::DEFAULT_LIMIT, $this->getProvider()->getForCity($this->paris));
        self::assertCount(1, $this->getProvider()->getForCity($this->paris, 1));
    }

    private function createBoulogne(): City
    {
        return CityFactory::createOne([
            'name' => 'Boulogne-sur-Mer',
            'latitude' => 50.7264,
            'longitude' => 1.6147,
            'country' => $this->paris->getCountry(),
        ]);
    }

    private function createParisVenue(): Place
    {
        return PlaceFactory::createOne(['name' => 'Le Bataclan', 'city' => $this->paris, 'country' => $this->paris->getCountry()]);
    }

    private function getProvider(): PartnerOfferProvider
    {
        // A fresh one: the offers are read once per request
        $provider = self::getContainer()->get(PartnerOfferProvider::class);
        $provider->reset();

        return $provider;
    }

    /**
     * @param list<PartnerOffer> $offers
     *
     * @return list<string|null>
     */
    private function getNames(array $offers): array
    {
        return array_map(static fn (PartnerOffer $offer): ?string => $offer->getName(), $offers);
    }
}
