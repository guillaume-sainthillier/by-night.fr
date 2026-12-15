<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Parser\Toulouse;

use App\Dto\CityDto;
use App\Dto\CountryDto;
use App\Dto\EventDto;
use App\Dto\PlaceDto;
use App\Dto\TagDto;
use App\Enum\EventStatus;
use App\Handler\EventHandler;
use App\Parser\AbstractParser;
use DateTimeImmutable;
use Override;
use Psr\Log\LoggerInterface;
use Silarhi\TimeBundle\Zone\TimeZones;
use Symfony\Component\Messenger\MessageBusInterface;

final class BikiniParser extends AbstractParser
{
    private const string EVENTS_URL = 'https://lebikini.com/events.json';

    public function __construct(
        LoggerInterface $logger,
        MessageBusInterface $messageBus,
        EventHandler $eventHandler,
        private readonly TimeZones $timeZones,
    ) {
        parent::__construct($logger, $messageBus, $eventHandler);
    }

    public static function getParserName(): string
    {
        return 'Bikini';
    }

    #[Override]
    public function isEnabled(): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     */
    protected function fetchEvents(?DateTimeImmutable $since, bool $includePast): iterable
    {
        // Récupère les différents liens à parser depuis le flux RSS
        $data = json_decode(file_get_contents(self::EVENTS_URL), true, 512, \JSON_THROW_ON_ERROR);

        foreach ($data['events'] as $eventAsArray) {
            yield $this->mapRecord(fn (): EventDto => $this->arrayToDto($eventAsArray), ['data' => $eventAsArray]);
        }
    }

    private function arrayToDto(array $data): object
    {
        // Timestamps: the times are those of the venue, not UTC (an end equal to the start is dropped by the Cleaner)
        $startDate = DateTimeImmutable::createFromFormat('U', (string) $data['startTime'])->setTimezone($this->timeZones->app());
        $endDate = DateTimeImmutable::createFromFormat('U', (string) $data['endTime'])->setTimezone($this->timeZones->app());

        $placeParts = explode("\n", (string) $data['place']['address']);
        $placeParts = array_map(trim(...), $placeParts);

        $event = new EventDto();
        $event->fromData = self::getParserName();
        $event->externalId = $data['id'];
        $event->name = $data['title'];
        $event->startDate = $startDate;
        $event->endDate = $endDate;
        $event->startTime = $startDate;
        $event->endTime = $endDate;
        $event->description = $data['htmlDescription'];
        $event->type = 'Concert, Musique';

        $categoryLabel = $data['style'] ?? null;
        if (null !== $categoryLabel && '' !== trim($categoryLabel)) {
            $event->category = TagDto::fromString($categoryLabel);
        }

        $event->source = $data['url'];
        $event->websiteContacts = [$data['ticketUrl']];
        $event->imageUrl = $data['image'];
        $event->status = 'postponed' === $data['status'] ? EventStatus::Postponed : null;
        $event->prices = implode(' // ', $data['prices']);

        $place = new PlaceDto();
        $place->name = $data['place']['name'];

        $city = new CityDto();

        if (\count($placeParts) >= 2) {
            if (preg_match("#^(\d+) (.+)$#", end($placeParts), $postalCodeAndCity)) {
                $city->postalCode = $postalCodeAndCity[1];
                $city->name = $postalCodeAndCity[2];
            }

            $place->street = 3 === \count($placeParts) ? $placeParts[1] : $placeParts[0];
        }

        $country = new CountryDto();
        $country->code = 'FR';

        $city->country = $country;

        $place->country = $country;

        $place->city = $city;

        $event->place = $place;

        return $event;
    }

    /**
     * {@inheritDoc}
     */
    public function getCommandName(): string
    {
        return 'toulouse.bikini';
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public static function getParserVersion(): string
    {
        return '2.0';
    }
}
