<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Cdn;

use App\App\Location;
use App\Cdn\AgendaPageCache;
use App\Entity\City;
use App\Entity\Country;
use App\Entity\Event;
use App\Entity\Place;
use App\Search\SearchEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Response;

final class AgendaPageCacheTest extends TestCase
{
    private const string NOW = '2026-12-07 10:00:00';

    /** Name, latitude, longitude */
    private const array CITIES = [
        'toulouse' => [1, 43.6045, 1.4440],
        'blagnac' => [2, 43.6363, 1.3906],
        'muret' => [3, 43.4614, 1.3268],
        'albi' => [4, 43.9289, 2.1464],
        'brest' => [5, 48.3904, -4.4861],
        'quimper' => [6, 47.9960, -4.1024],
        'geneve' => [7, 46.2044, 6.1432],
        'annemasse' => [8, 46.1934, 6.2342],
    ];

    public function testThePageStaysCachedUntilMidnight(): void
    {
        self::assertSame(14 * 3600, new AgendaPageCache(new MockClock(self::NOW))->sharedMaxAge());
    }

    public function testNeverCachesForLessThanAMinute(): void
    {
        self::assertSame(60, new AgendaPageCache(new MockClock('2026-12-07 23:59:30'))->sharedMaxAge());
    }

    public function testAppliesTheLifetimeAndTheTags(): void
    {
        $response = new AgendaPageCache(new MockClock(self::NOW))->applyTo(new Response(), $this->cityLocation('toulouse'), SearchEvent::DEFAULT_RANGE);

        self::assertSame(14 * 3600, $response->getMaxAge());
        $tags = explode(',', (string) $response->headers->get('Cache-Tag'));
        self::assertSame(['agenda', 'agenda-city-1'], \array_slice($tags, 0, 2));
        self::assertContains(AgendaPageCache::areaTag(43.6045, 1.4440), $tags);
    }

    /**
     * The area filter lists the events of the cities whose centre lies within the radius: each of them purges the page.
     */
    #[DataProvider('provideNeighbours')]
    public function testTheEventsOfTheCitiesAroundPurgeThePage(string $page, string $eventCity, int $range): void
    {
        [, $latitude, $longitude] = self::CITIES[$eventCity];
        $pageTags = new AgendaPageCache(new MockClock(self::NOW))->pageTags($this->cityLocation($page), $range);

        self::assertContains(AgendaPageCache::areaTag($latitude, $longitude), $pageTags);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function provideNeighbours(): iterable
    {
        yield 'Blagnac on the page of Toulouse (7 km)' => ['toulouse', 'blagnac', 25];
        yield 'Muret on the page of Toulouse (20 km)' => ['toulouse', 'muret', 25];
        yield 'Albi on the page of Toulouse 100 km around (67 km)' => ['toulouse', 'albi', 100];
        yield 'Quimper on the page of Brest 100 km around (61 km), west of Greenwich' => ['brest', 'quimper', 100];
        yield 'Annemasse on the page of Geneva, across the border (7 km)' => ['geneve', 'annemasse', 25];
    }

    public function testTheEventsOfFarCitiesLeaveThePage(): void
    {
        [, $latitude, $longitude] = self::CITIES['albi'];
        $pageTags = new AgendaPageCache(new MockClock(self::NOW))->pageTags($this->cityLocation('toulouse'), 25);

        self::assertNotContains(AgendaPageCache::areaTag($latitude, $longitude), $pageTags);
    }

    public function testTheWidestRadiusBoundsTheTags(): void
    {
        $cache = new AgendaPageCache(new MockClock(self::NOW));

        self::assertSame(
            $cache->pageTags($this->cityLocation('toulouse'), SearchEvent::MAX_RANGE),
            $cache->pageTags($this->cityLocation('toulouse'), 100_000),
        );
        self::assertLessThan(150, \count($cache->pageTags($this->cityLocation('toulouse'), SearchEvent::MAX_RANGE)));
    }

    public function testACountryPageIsPurgedByItsEvents(): void
    {
        $france = new Country()->setId('FR');
        $pageTags = new AgendaPageCache(new MockClock(self::NOW))->pageTags(new Location()->setCountry($france), SearchEvent::DEFAULT_RANGE);

        self::assertSame(['agenda', 'agenda-country-fr'], $pageTags);
        self::assertContains('agenda-country-fr', AgendaPageCache::tagsOfEvent($this->event('toulouse')));
    }

    public function testAnEventPurgesItsCityItsCellAndItsCountry(): void
    {
        self::assertSame(
            ['agenda-city-2', AgendaPageCache::areaTag(43.6363, 1.3906), 'agenda-country-fr'],
            AgendaPageCache::tagsOfEvent($this->event('blagnac')),
        );
    }

    public function testAnEventWithoutAVenuePurgesNothing(): void
    {
        self::assertSame([], AgendaPageCache::tagsOfEvent(new Event()));
    }

    private function cityLocation(string $name): Location
    {
        return new Location()->setCity($this->city($name));
    }

    private function city(string $name): City
    {
        [$id, $latitude, $longitude] = self::CITIES[$name];

        return new City()->setId($id)->setLatitude($latitude)->setLongitude($longitude)->setName($name);
    }

    private function event(string $city): Event
    {
        return new Event()->setPlace(new Place()->setCity($this->city($city))->setCountry(new Country()->setId('FR')));
    }
}
