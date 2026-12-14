<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Parser\Common;

use App\Dto\EventDto;
use App\Dto\EventTimesheetDto;
use App\Enum\EventStatus;
use App\Factory\AdminZone1Factory;
use App\Factory\CountryFactory;
use App\Handler\EventHandler;
use App\Import\EventPublicationGuard;
use App\Message\RemoveSourceEvents;
use App\Parser\Common\OpenAgendaParser;
use App\Repository\CountryRepository;
use App\Tests\AppKernelTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Silarhi\TimeBundle\Zone\TimeZones;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;

/**
 * The feed's location.countryCode is not always the clean ISO alpha-2 it should be.
 * Whatever the parser puts in CountryDto::$code is compared against Country::$id all the
 * way down, so it must leave here canonical or not at all.
 */
final class OpenAgendaParserTest extends AppKernelTestCase
{
    private OpenAgendaParser $parser;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = self::getContainer()->get(OpenAgendaParser::class);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFeedCountryCodes(): iterable
    {
        yield 'canonical' => ['FR'];
        yield 'lower-cased' => ['fr'];
        yield 'mixed case' => ['Fr'];
        yield 'padded' => [' FR '];
    }

    #[DataProvider('provideFeedCountryCodes')]
    public function testCountryCodeIsCanonicalisedToIsoAlpha2(string $feedValue): void
    {
        $dto = $this->arrayToDto(self::feedEvent(['countryCode' => $feedValue]));

        self::assertInstanceOf(EventDto::class, $dto);
        self::assertSame('FR', $dto->place?->country?->code);
        self::assertSame($dto->place?->country, $dto->place?->city?->country, 'City and place share one country DTO');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideUnusableCountryCodes(): iterable
    {
        yield 'empty string' => [''];
        yield 'blank' => ['   '];
        yield 'null' => [null];
        yield 'alpha-3' => ['FRA'];
        yield 'country name' => ['France'];
    }

    #[DataProvider('provideUnusableCountryCodes')]
    public function testUnusableCountryCodeWithoutRegionSkipsTheEvent(mixed $feedValue): void
    {
        // Nothing to resolve the country from: better no event than an event that can
        // never be searched by location.
        self::assertNull($this->arrayToDto(self::feedEvent(['countryCode' => $feedValue, 'adminLevel1' => null, 'adminLevel2' => null])));
    }

    #[DataProvider('provideUnusableCountryCodes')]
    public function testUnusableCountryCodeFallsBackOnTheRegion(mixed $feedValue): void
    {
        $france = CountryFactory::france()->create();
        AdminZone1Factory::createOne(['name' => 'Occitanie', 'country' => $france]);

        $dto = $this->arrayToDto(self::feedEvent(['countryCode' => $feedValue, 'adminLevel1' => 'Occitanie', 'adminLevel2' => 'Haute-Garonne']));

        self::assertInstanceOf(EventDto::class, $dto);
        self::assertSame('FR', $dto->place?->country?->code, 'The region names the country when the code cannot');
    }

    public function testEachTimingKeepsItsStartAndEndTimes(): void
    {
        // A day with a morning and an afternoon session, then an evening with no end time
        $dto = $this->arrayToDto(self::feedEvent(event: ['timings' => [
            ['begin' => '2026-09-01T09:00:00+02:00', 'end' => '2026-09-01T12:30:00+02:00'],
            ['begin' => '2026-09-01T13:30:00+02:00', 'end' => '2026-09-01T18:30:00+02:00'],
            ['begin' => '2026-09-02T20:00:00+02:00', 'end' => '2026-09-02T20:00:00+02:00'],
        ]]));

        self::assertInstanceOf(EventDto::class, $dto);
        self::assertSame(
            [['09:00', '12:30'], ['13:30', '18:30'], ['20:00', '20:00']],
            array_map(static fn (EventTimesheetDto $timesheet): array => [$timesheet->startTime?->format('H:i'), $timesheet->endTime?->format('H:i')], $dto->timesheets),
            'The end repeating the start is dropped by the Cleaner',
        );
        self::assertSame('2026-09-01', $dto->timesheets[0]->startAt?->format('Y-m-d'));
        self::assertNull($dto->timesheets[0]->hours);
        self::assertNull($dto->hours);
    }

    public function testAnEmptyLongDescriptionFallsBackOnTheDescription(): void
    {
        $dto = $this->arrayToDto(self::feedEvent(event: ['longDescription' => '', 'description' => 'Concert de jazz en plein air']));

        self::assertInstanceOf(EventDto::class, $dto);
        self::assertStringContainsString('Concert de jazz en plein air', (string) $dto->description);
    }

    public function testTheRegistrationLinkIsTheTicketing(): void
    {
        $dto = $this->arrayToDto(self::feedEvent(location: ['website' => 'https://www.parc.fr'], event: ['registration' => [
            ['type' => 'phone', 'value' => '05 61 00 00 00'],
            ['type' => 'link', 'value' => 'https://billetterie.parc.fr/concert'],
        ]]));

        self::assertInstanceOf(EventDto::class, $dto);
        self::assertSame('https://billetterie.parc.fr/concert', $dto->ticketUrl);
        self::assertSame(['https://billetterie.parc.fr/concert', 'https://www.parc.fr'], $dto->websiteContacts);
    }

    public function testTheTownKeepsItsInseeCode(): void
    {
        self::assertSame('31555', $this->arrayToDto(self::feedEvent(location: ['insee' => '31555']))?->place?->city?->officialCode);
        self::assertNull($this->arrayToDto(self::feedEvent(location: ['insee' => '']))?->place?->city?->officialCode);
    }

    public function testAnEventWithoutARegistrationLinkHasNoTicketing(): void
    {
        $dto = $this->arrayToDto(self::feedEvent(location: ['website' => 'https://www.parc.fr']));

        self::assertInstanceOf(EventDto::class, $dto);
        self::assertNull($dto->ticketUrl, "The venue's website is no ticketing");
    }

    /**
     * @return iterable<string, array{mixed, ?EventStatus}>
     */
    public static function provideStatuses(): iterable
    {
        yield 'scheduled' => [['id' => 1, 'label' => ['fr' => 'Programmé']], null];
        yield 'rescheduled' => [['id' => 2, 'label' => ['fr' => 'Reprogrammé']], EventStatus::Rescheduled];
        yield 'moved online' => [['id' => 3, 'label' => ['fr' => 'Déplacé en ligne']], EventStatus::MovedOnline];
        yield 'postponed' => [['id' => 4, 'label' => ['fr' => 'Reporté']], EventStatus::Postponed];
        yield 'full' => [['id' => 5, 'label' => ['fr' => 'Complet']], EventStatus::SoldOut];
        yield 'cancelled' => [['id' => 6, 'label' => ['fr' => 'Annulé']], EventStatus::Cancelled];
        yield 'without labels' => [6, EventStatus::Cancelled];
        yield 'missing' => [null, null];
    }

    #[DataProvider('provideStatuses')]
    public function testTheStatusOfTheEventIsKept(mixed $feedStatus, ?EventStatus $status): void
    {
        $dto = $this->arrayToDto(self::feedEvent(event: ['status' => $feedStatus]));

        self::assertInstanceOf(EventDto::class, $dto);
        self::assertSame($status, $dto->status);
    }

    private function arrayToDto(array $data): ?EventDto
    {
        $method = new ReflectionMethod(OpenAgendaParser::class, 'arrayToDto');

        /** @var EventDto|null $dto */
        $dto = $method->invoke($this->parser, $data, 'agenda-de-test');

        return $dto;
    }

    /**
     * A minimal event as the events endpoint returns it (detailed=1, monolingual=fr).
     *
     * @param array<string, mixed> $location overrides for the embedded location
     * @param array<string, mixed> $event    top-level overrides (timings, ...)
     *
     * @return array<string, mixed>
     */
    private static function feedEvent(array $location = [], array $event = []): array
    {
        return array_replace([
            'uid' => 123456,
            'slug' => 'concert-au-parc',
            'title' => 'Concert au parc',
            'description' => 'Un concert en plein air dans le parc municipal.',
            'longDescription' => null,
            'updatedAt' => '2026-09-01T10:00:00+02:00',
            'timings' => [
                ['begin' => '2026-10-01T20:00:00+02:00', 'end' => '2026-10-01T22:00:00+02:00'],
            ],
            'keywords' => ['musique'],
            'image' => null,
            'registration' => [],
            'conditions' => 'Gratuit',
            'location' => array_replace([
                'uid' => 987,
                'name' => 'Parc municipal',
                'address' => '1 rue du Parc, 31000 Toulouse',
                'city' => 'Toulouse',
                'postalCode' => '31000',
                'countryCode' => 'FR',
                'adminLevel1' => 'Occitanie',
                'adminLevel2' => 'Haute-Garonne',
                'latitude' => 43.604652,
                'longitude' => 1.444209,
                'website' => null,
                'phone' => null,
                'email' => null,
            ], $location),
        ], $event);
    }

    public function testTheAgendaListGivesUpAfterAFewFailedAttempts(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('{"message":"invalid key"}', ['http_code' => 401]);
        });
        $parser = new OpenAgendaParser(
            new NullLogger(),
            self::getContainer()->get(MessageBusInterface::class),
            self::getContainer()->get(EventHandler::class),
            $client,
            self::getContainer()->get(CountryRepository::class),
            'revoked-key',
            self::getContainer()->get(TimeZones::class),
        );

        try {
            $parser->parse(null);
            self::fail('A key the API keeps refusing must fail the run');
        } catch (ClientExceptionInterface) {
        }

        self::assertSame(3, $requests);
    }

    public function testAnEventPageRefusedOnceIsAskedAgain(): void
    {
        // The gateway answered 403 once in the middle of a backfill (2026-10-05), the next request went through
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            return 1 === ++$requests
                ? new MockResponse('', ['http_code' => 403])
                : new MockResponse(json_encode(['events' => [self::feedEvent()], 'after' => null], \JSON_THROW_ON_ERROR));
        });
        $parser = new OpenAgendaParser(
            new NullLogger(),
            self::getContainer()->get(MessageBusInterface::class),
            self::getContainer()->get(EventHandler::class),
            $client,
            self::getContainer()->get(CountryRepository::class),
            'key',
            self::getContainer()->get(TimeZones::class),
        );

        $events = iterator_to_array(new ReflectionMethod($parser, 'getAgendaEvents')->invoke($parser, null, false, 42), false);

        self::assertCount(1, $events);
        self::assertSame(2, $requests);
    }

    public function testAnEventPageGivesUpAfterAFewFailedAttempts(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('', ['http_code' => 403]);
        });
        $parser = new OpenAgendaParser(
            new NullLogger(),
            self::getContainer()->get(MessageBusInterface::class),
            self::getContainer()->get(EventHandler::class),
            $client,
            self::getContainer()->get(CountryRepository::class),
            'key',
            self::getContainer()->get(TimeZones::class),
        );

        try {
            iterator_to_array(new ReflectionMethod($parser, 'getAgendaEvents')->invoke($parser, null, false, 42));
            self::fail('An event page the API keeps refusing must fail the run');
        } catch (ClientExceptionInterface) {
        }

        self::assertSame(3, $requests);
    }

    public function testAFullImportFetchesTheEventsNotOverYet(): void
    {
        $eventQueries = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$eventQueries): MockResponse {
            if (str_contains($url, '/events')) {
                parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
                if (!isset($query['removed'])) {
                    $eventQueries[] = $query;
                }

                return new MockResponse('{"events":[],"after":null}');
            }

            return new MockResponse(json_encode([
                'agendas' => [self::feedAgenda(42, current: 1, upcoming: 1)],
                'after' => null,
            ], \JSON_THROW_ON_ERROR));
        });
        $parser = new OpenAgendaParser(
            new NullLogger(),
            self::getContainer()->get(MessageBusInterface::class),
            self::getContainer()->get(EventHandler::class),
            $client,
            self::getContainer()->get(CountryRepository::class),
            'key',
            self::getContainer()->get(TimeZones::class),
        );

        $parser->parse(null);

        // An exhibition begun last week is still worth listing: the filter must not be on the start
        self::assertCount(1, $eventQueries);
        self::assertSame(['current', 'upcoming'], $eventQueries[0]['relative'] ?? null);
        self::assertArrayNotHasKey('timings', $eventQueries[0]);
    }

    public function testABackfillFetchesTheEventsWhateverTheirDates(): void
    {
        $eventQueries = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$eventQueries): MockResponse {
            if (str_contains($url, '/events')) {
                parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
                if (!isset($query['removed'])) {
                    $eventQueries[] = $query;
                }

                return new MockResponse('{"events":[],"after":null}');
            }

            return new MockResponse(json_encode([
                'agendas' => [self::feedAgenda(42, current: 1, upcoming: 1)],
                'after' => null,
            ], \JSON_THROW_ON_ERROR));
        });
        $parser = new OpenAgendaParser(
            new NullLogger(),
            self::getContainer()->get(MessageBusInterface::class),
            self::getContainer()->get(EventHandler::class),
            $client,
            self::getContainer()->get(CountryRepository::class),
            'key',
            self::getContainer()->get(TimeZones::class),
        );

        $parser->parse(null, includePast: true);

        self::assertCount(1, $eventQueries);
        self::assertArrayNotHasKey('relative', $eventQueries[0]);
        self::assertArrayNotHasKey('updatedAt', $eventQueries[0]);
        self::assertArrayNotHasKey('timings', $eventQueries[0]);
    }

    public function testAnEmojiCutInHalfDoesNotStopTheAgenda(): void
    {
        // "\ud83d" without its low half: json_decode() rejects the whole page over it
        $page = str_replace('Concert au parc', 'Concert au parc \\ud83d', json_encode([
            'events' => [self::feedEvent()],
            'after' => null,
        ], \JSON_THROW_ON_ERROR));
        $parser = new OpenAgendaParser(
            new NullLogger(),
            self::getContainer()->get(MessageBusInterface::class),
            self::getContainer()->get(EventHandler::class),
            new MockHttpClient(new MockResponse($page)),
            self::getContainer()->get(CountryRepository::class),
            'key',
            self::getContainer()->get(TimeZones::class),
        );

        $events = iterator_to_array(new ReflectionMethod($parser, 'getAgendaEvents')->invoke($parser, null, false, 42), false);

        self::assertCount(1, $events);
        self::assertSame("Concert au parc \u{FFFD}", $events[0]['title']);
    }

    public function testEveryAgendaWithAnEventNotOverYetIsRead(): void
    {
        $readAgendas = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$readAgendas): MockResponse {
            if (preg_match('#/agendas/(\d+)/events#', $url, $matches)) {
                if (!str_contains($url, 'removed=1')) {
                    $readAgendas[] = (int) $matches[1];
                }

                return new MockResponse('{"events":[],"after":null}');
            }

            return new MockResponse(json_encode([
                'agendas' => [
                    self::feedAgenda(1, current: 2, upcoming: 5),
                    self::feedAgenda(2, current: 0, upcoming: 3),
                    self::feedAgenda(3, current: 1, upcoming: 0),
                    self::feedAgenda(4, current: 0, upcoming: 0),
                ],
                'after' => null,
            ], \JSON_THROW_ON_ERROR));
        });
        $parser = new OpenAgendaParser(
            new NullLogger(),
            self::getContainer()->get(MessageBusInterface::class),
            self::getContainer()->get(EventHandler::class),
            $client,
            self::getContainer()->get(CountryRepository::class),
            'key',
            self::getContainer()->get(TimeZones::class),
        );

        $parser->parse(null);

        // A season announced weeks ahead has nothing running yet, an agenda down to its last
        // exhibition has nothing to come: only the agenda with every event over is skipped
        self::assertSame([1, 2, 3], $readAgendas);
    }

    public function testABackfillReadsEveryAgendaWithAnEventEvenLongOver(): void
    {
        $readAgendas = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$readAgendas): MockResponse {
            if (preg_match('#/agendas/(\d+)/events#', $url, $matches)) {
                if (!str_contains($url, 'removed=1')) {
                    $readAgendas[] = (int) $matches[1];
                }

                return new MockResponse('{"events":[],"after":null}');
            }

            return new MockResponse(json_encode([
                'agendas' => [
                    self::feedAgenda(1, current: 2, upcoming: 5),
                    self::feedAgenda(2, current: 0, upcoming: 0, passed: 1),
                    self::feedAgenda(3, current: 0, upcoming: 0, passed: 0),
                    self::feedAgenda(4, current: 0, upcoming: 3, passed: 0),
                ],
                'after' => null,
            ], \JSON_THROW_ON_ERROR));
        });
        $parser = new OpenAgendaParser(
            new NullLogger(),
            self::getContainer()->get(MessageBusInterface::class),
            self::getContainer()->get(EventHandler::class),
            $client,
            self::getContainer()->get(CountryRepository::class),
            'key',
            self::getContainer()->get(TimeZones::class),
        );

        $parser->parse(null, includePast: true);

        // Only the agenda without a single published event has nothing to give
        self::assertSame([1, 2, 4], $readAgendas);
    }

    public function testTheEventsRemovedFromAnAgendaSinceThePreviousRunAreRemoved(): void
    {
        $removedQueries = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$removedQueries): MockResponse {
            if (str_contains($url, '/events')) {
                parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
                if (!isset($query['removed'])) {
                    return new MockResponse('{"events":[],"after":null}');
                }

                $removedQueries[] = $query;

                // As the API answers removed=1: the uid, and nothing else worth reading
                return new MockResponse('{"events":[{"uid":25537140,"removed":true},{"uid":53307891,"removed":true}],"after":null}');
            }

            return new MockResponse(json_encode([
                'agendas' => [self::feedAgenda(42, current: 1, upcoming: 1)],
                'after' => null,
            ], \JSON_THROW_ON_ERROR));
        });
        $removals = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$removals): Envelope {
            if ($message instanceof RemoveSourceEvents) {
                $removals[] = $message;
            }

            return new Envelope($message);
        });
        $parser = new OpenAgendaParser(
            new NullLogger(),
            $bus,
            self::getContainer()->get(EventHandler::class),
            $client,
            self::getContainer()->get(CountryRepository::class),
            'key',
            self::getContainer()->get(TimeZones::class),
        );
        $parser->setPublicationGuard(self::getContainer()->get(EventPublicationGuard::class));

        $parser->parse(new DateTimeImmutable('2026-10-05 03:00:00', new DateTimeZone('UTC')));

        self::assertCount(1, $removedQueries);
        self::assertSame('1', $removedQueries[0]['removed']);
        self::assertSame(['gte' => '2026-10-05T02:00:00+00:00'], $removedQueries[0]['updatedAt'], 'Removed since the previous run, safety margin included');
        self::assertCount(1, $removals);
        self::assertSame('openagenda', $removals[0]->externalOrigin);
        self::assertSame(['25537140', '53307891'], $removals[0]->externalIds);
        self::assertSame('https://openagenda.com/agenda-42/events/', $removals[0]->sourcePrefix, 'Only gone from the agenda it was imported from');
        self::assertSame(2, $parser->getRemovedEvents());
    }

    /**
     * An agenda as the agenda list returns it (fields=summary).
     *
     * @return array<string, mixed>
     */
    private static function feedAgenda(int $uid, int $current, int $upcoming, int $passed = 10): array
    {
        return [
            'uid' => $uid,
            'slug' => 'agenda-' . $uid,
            'summary' => ['publishedEvents' => ['passed' => $passed, 'current' => $current, 'upcoming' => $upcoming]],
        ];
    }
}
