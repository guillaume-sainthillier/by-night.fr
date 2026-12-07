<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Cdn;

use App\App\Location;
use App\Entity\Event;
use App\Search\SearchEvent;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * How long Cloudflare keeps a visitor's agenda page (a location, its dates, its categories, its venues, its tags), and
 * the tags that purge it.
 *
 * The page stays cached until midnight, when its days move on, and is purged whenever the search index changes an event
 * it may list (AgendaPagePurger). A city's agenda lists the events of the cities around it (EventElasticaRepository's
 * area filter, on the distance between the cities): the page carries the tag of every cell of a grid its circle
 * touches, and an event purges the cell of its city, as well as the city's own tag and its country's.
 */
final readonly class AgendaPageCache
{
    /** Every agenda page */
    public const string TAG = 'agenda';

    /** The side of a cell of the grid, in degrees: ~28 km of latitude, ~19 km of longitude in France */
    private const float CELL_DEGREES = 0.25;

    /** Under the shortest degree of latitude (110.57 km, at the equator): the square around a circle never falls short */
    private const float KM_PER_DEGREE = 110.0;

    private const int MAX_AGE = 86400;

    /** Below this, Cloudflare would ask the origin again at once: not worth a cache entry */
    private const int MIN_MAX_AGE = 60;

    public function __construct(private ClockInterface $clock)
    {
    }

    public static function cityTag(int $cityId): string
    {
        return 'agenda-city-' . $cityId;
    }

    public static function countryTag(string $countryId): string
    {
        return 'agenda-country-' . strtolower($countryId);
    }

    public static function areaTag(float $latitude, float $longitude): string
    {
        return self::cellTag((int) floor($latitude / self::CELL_DEGREES), (int) floor($longitude / self::CELL_DEGREES));
    }

    /**
     * @param int $range the radius searched around a city, in km
     */
    public function applyTo(Response $response, Location $location, int $range): Response
    {
        $response->setSharedMaxAge($this->sharedMaxAge());
        $response->headers->set('Cache-Tag', implode(',', $this->pageTags($location, $range)));

        return $response;
    }

    /**
     * Until midnight, when the agenda's days move on: "aujourd'hui" becomes another day, the events of the day are over.
     */
    public function sharedMaxAge(): int
    {
        $now = $this->clock->now();
        $untilMidnight = $now->setTime(0, 0)->modify('+1 day')->getTimestamp() - $now->getTimestamp();

        return max(self::MIN_MAX_AGE, min(self::MAX_AGE, $untilMidnight));
    }

    /**
     * @param int $range the radius searched around a city, in km
     *
     * @return list<string>
     */
    public function pageTags(Location $location, int $range): array
    {
        $tags = [self::TAG];
        if ($location->isCountry() && null !== $countryId = $location->getCountry()?->getId()) {
            $tags[] = self::countryTag($countryId);
        }

        $city = $location->isCity() ? $location->getCity() : null;
        if (null !== $cityId = $city?->getId()) {
            $tags[] = self::cityTag($cityId);
        }

        $latitude = $city?->getLatitude();
        $longitude = $city?->getLongitude();
        if (null !== $latitude && null !== $longitude) {
            // An invalid radius lists nothing (the form refuses it): the widest one still bounds the header
            array_push($tags, ...self::areaTags($latitude, $longitude, max(0, min(SearchEvent::MAX_RANGE, $range))));
        }

        return $tags;
    }

    /**
     * The tags of the agenda pages that list, or listed, an event of this city and this country.
     *
     * @return list<string>
     */
    public static function eventTags(?int $cityId, ?float $latitude, ?float $longitude, ?string $countryId): array
    {
        $tags = [];
        if (null !== $cityId) {
            $tags[] = self::cityTag($cityId);
        }
        if (null !== $latitude && null !== $longitude) {
            $tags[] = self::areaTag($latitude, $longitude);
        }
        if (null !== $countryId) {
            $tags[] = self::countryTag($countryId);
        }

        return $tags;
    }

    /**
     * @return list<string>
     */
    public static function tagsOfEvent(Event $event): array
    {
        $place = $event->getPlace();
        $city = $place?->getCity();

        return self::eventTags($city?->getId(), $city?->getLatitude(), $city?->getLongitude(), $place?->getCountry()?->getId());
    }

    /**
     * The cells of the grid a circle touches: those of the square around it.
     *
     * @return list<string>
     */
    private static function areaTags(float $latitude, float $longitude, int $range): array
    {
        $latitudeDelta = $range / self::KM_PER_DEGREE;
        // A degree of longitude is shortest on the side of the square nearest the pole
        $farthestLatitude = min(89.0, abs($latitude) + $latitudeDelta);
        $longitudeDelta = $range / (self::KM_PER_DEGREE * cos(deg2rad($farthestLatitude)));

        $tags = [];
        for ($row = (int) floor(($latitude - $latitudeDelta) / self::CELL_DEGREES); $row <= (int) floor(($latitude + $latitudeDelta) / self::CELL_DEGREES); ++$row) {
            for ($column = (int) floor(($longitude - $longitudeDelta) / self::CELL_DEGREES); $column <= (int) floor(($longitude + $longitudeDelta) / self::CELL_DEGREES); ++$column) {
                $tags[] = self::cellTag($row, $column);
            }
        }

        return $tags;
    }

    private static function cellTag(int $row, int $column): string
    {
        return \sprintf('agenda-area-%d_%d', $row, $column);
    }
}
