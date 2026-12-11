<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Parser\Common;

use App\Dto\CityDto;
use App\Dto\CountryDto;
use App\Dto\EventDto;
use App\Dto\PlaceDto;
use App\Parser\AbstractParser;
use DateTimeImmutable;

use function Symfony\Component\Clock\now;

use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Publishes 100 "test" events in Marseille: a development tool, absent from the other environments
 * so that app:events:import without a parser name never runs it.
 */
#[When(env: 'dev')]
final class TestParser extends AbstractParser
{
    public static function getParserName(): string
    {
        return 'test';
    }

    protected function fetchEvents(?DateTimeImmutable $since, bool $includePast): iterable
    {
        $placeId = 'SP-9999999-' . random_int(0, 100000);
        $placeName = 'CECI ' . random_int(0, 50000) . 'EST UNIQUE - ' . random_int(0, 100000);
        for ($i = 1; $i <= 100; ++$i) {
            $eventDto = new EventDto();
            $eventDto->name = 'test';
            $eventDto->description = 'bonjour ça va';
            $eventDto->startDate = now();
            $eventDto->endDate = now();
            $eventDto->externalId = 'SP-99999-' . $i;
            $place = new PlaceDto();
            $place->externalId = $placeId;
            $place->name = $placeName;
            $city = new CityDto();
            $city->name = 'Marseille';
            $city->postalCode = '13005';

            $country = new CountryDto();
            $country->code = 'FR';

            $city->country = $country;
            $place->country = $country;
            $place->city = $city;

            $eventDto->place = $place;

            yield $eventDto;
        }
    }

    public function getCommandName(): string
    {
        return 'test';
    }
}
