<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Handler;

use App\Dto\CityDto;
use App\Dto\CountryDto;
use App\Dto\EventDto;
use App\Dto\EventTimesheetDto;
use App\Dto\PlaceDto;
use App\Dto\TagDto;
use App\Entity\Event;
use App\EntityFactory\EventEntityFactory;
use App\Enum\Category;
use App\Factory\CityFactory;
use App\Factory\CountryFactory;
use App\Factory\EventFactory;
use App\Factory\ParserDataFactory;
use App\Factory\ParserHistoryFactory;
use App\Factory\PlaceFactory;
use App\Factory\TagFactory;
use App\Factory\UserFactory;
use App\Factory\ZipCityFactory;
use App\Handler\DoctrineEventHandler;
use App\Handler\EntityProviderHandler;
use App\Handler\EventImageDownloadScheduler;
use App\Import\EventCategoryResolver;
use App\Import\EventContentHasher;
use App\Import\Firewall;
use App\Reject\Reject;
use App\Repository\EventRepository;
use App\Repository\PlaceRepository;
use App\Tests\AppKernelTestCase;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Middleware\BacktraceDebugDataHolder;
use Override;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

use function Zenstruck\Foundry\Persistence\save;

/**
 * Integration tests for DoctrineEventHandler.
 *
 * These tests require a working database connection and use DAMA Doctrine Test Bundle
 * for automatic transaction rollback between tests.
 */
final class DoctrineEventHandlerTest extends AppKernelTestCase
{
    private DoctrineEventHandler $handler;

    private EventRepository $eventRepository;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->handler = self::getContainer()->get(DoctrineEventHandler::class);
        $this->eventRepository = self::getContainer()->get(EventRepository::class);
    }

    public function testInsertNewEvent(): void
    {
        // Arrange: Create a new event DTO with required fields
        $dto = new EventDto();
        $dto->name = 'Test Concert 2025';
        $dto->description = 'This is a test concert happening in 2025';
        $dto->startDate = new DateTimeImmutable('+1 week');
        $dto->endDate = new DateTimeImmutable('+1 week +3 hours');
        $dto->externalId = 'test-event-001';
        $dto->externalOrigin = 'test-parser';
        $dto->parserVersion = '1.0';

        // Create place
        $placeDto = new PlaceDto();
        $placeDto->name = 'Test Venue';
        $placeDto->street = '123 Test Street';

        $dto->place = $this->inFrance($placeDto);

        // Act: Insert the event
        $this->handler->handleOne($dto);

        // Assert: Check that the event was inserted in the database
        $events = $this->eventRepository->findBy(['externalId' => 'test-event-001']);

        $this->assertCount(1, $events, 'Event should be inserted in database');
        $event = $events[0];
        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('Test Concert 2025', $event->getName());
        $this->assertSame('This is a test concert happening in 2025', $event->getDescription());
        $this->assertSame('test-event-001', $event->getExternalId());
        $this->assertSame('test-parser', $event->getExternalOrigin());
        $this->assertNotNull($event->getId(), 'Event should have an ID after insertion');
    }

    public function testMergeWithExistingEvent(): void
    {
        // Arrange: Create an existing event in the database
        $country = CountryFactory::createOne(['id' => 'FR']);
        $city = CityFactory::createOne(['name' => 'Paris', 'country' => $country]);
        $place = PlaceFactory::createOne([
            'name' => 'Original Venue',
            'city' => $city,
            'country' => $country,
        ]);
        $user = UserFactory::createOne();

        $existingEvent = EventFactory::createOne([
            'name' => 'Original Event Name',
            'description' => 'Original description',
            'externalId' => 'merge-test-001',
            'externalOrigin' => 'test-parser',
            'place' => $place,
            'user' => $user,
            'startDate' => new DateTimeImmutable('+1 week'),
            'endDate' => new DateTimeImmutable('+1 week +2 hours'),
        ]);

        $originalId = $existingEvent->getId();

        // Act: Create a DTO with the same external ID but different content
        $dto = new EventDto();
        $dto->name = 'Updated Event Name';
        $dto->description = 'Updated description with more details';
        $dto->externalId = 'merge-test-001';
        $dto->externalOrigin = 'test-parser';
        $dto->startDate = new DateTimeImmutable('+1 week');
        $dto->endDate = new DateTimeImmutable('+1 week +3 hours');
        $dto->parserVersion = '1.0';

        $placeDto = new PlaceDto();
        $placeDto->name = 'Updated Venue';
        $placeDto->street = '456 Updated Street';

        $dto->place = $this->inFrance($placeDto);

        $this->handler->handleOne($dto);

        // Assert: Check that the event was updated, not duplicated
        $events = $this->eventRepository->findBy(['externalId' => 'merge-test-001']);

        $this->assertCount(1, $events, 'Should still have only one event with this external ID');
        $event = $events[0];
        $this->assertSame($originalId, $event->getId(), 'Event ID should remain the same');
        $this->assertSame('Updated Event Name', $event->getName(), 'Name should be updated');
        $this->assertSame('Updated description with more details', $event->getDescription(), 'Description should be updated');
    }

    public function testNoDuplicatesByExternalId(): void
    {
        // Arrange: Insert the same event twice
        $dto1 = new EventDto();
        $dto1->name = 'Duplicate Test Event';
        $dto1->description = 'This event should not be duplicated';
        $dto1->startDate = new DateTimeImmutable('+2 weeks');
        $dto1->endDate = new DateTimeImmutable('+2 weeks +1 hour');
        $dto1->externalId = 'duplicate-test-001';
        $dto1->externalOrigin = 'test-parser';
        $dto1->parserVersion = '1.0';

        $placeDto1 = new PlaceDto();
        $placeDto1->name = 'Test Venue';
        $placeDto1->street = '789 Test Ave';

        $dto1->place = $this->inFrance($placeDto1);

        // First insertion
        $this->handler->handleOne($dto1);

        // Create a second DTO with the same external ID
        $dto2 = new EventDto();
        $dto2->name = 'Duplicate Test Event Modified';
        $dto2->description = 'This is a modified version';
        $dto2->startDate = new DateTimeImmutable('+2 weeks');
        $dto2->endDate = new DateTimeImmutable('+2 weeks +2 hours');
        $dto2->externalId = 'duplicate-test-001';
        $dto2->externalOrigin = 'test-parser';
        $dto2->parserVersion = '1.0';

        $placeDto2 = new PlaceDto();
        $placeDto2->name = 'Test Venue';
        $placeDto2->street = '789 Test Ave';

        $dto2->place = $this->inFrance($placeDto2);

        // Act: Second insertion with same external ID
        $this->handler->handleOne($dto2);

        // Assert: Verify only one event exists
        $events = $this->eventRepository->findBy([
            'externalId' => 'duplicate-test-001',
            'externalOrigin' => 'test-parser',
        ]);

        $this->assertCount(1, $events, 'Should have exactly one event, not duplicates');
        $this->assertSame('Duplicate Test Event Modified', $events[0]->getName(), 'Event should be updated with new data');
    }

    public function testMultipleEventsWithDifferentExternalIds(): void
    {
        // Arrange & Act: Insert multiple events with different external IDs
        $dtos = [];
        for ($i = 1; $i <= 3; ++$i) {
            $dto = new EventDto();
            $dto->name = 'Event Number ' . $i;
            $dto->description = 'Description for event ' . $i;
            $dto->startDate = new DateTimeImmutable(\sprintf('+%d weeks', $i));
            $dto->endDate = new DateTimeImmutable(\sprintf('+%d weeks +1 hour', $i));
            $dto->externalId = 'multi-test-00' . $i;
            $dto->externalOrigin = 'test-parser';
            $dto->parserVersion = '1.0';

            $placeDto = new PlaceDto();
            $placeDto->name = 'Venue ' . $i;
            $placeDto->street = $i . '00 Street';
            $dto->place = $this->inFrance($placeDto);

            $dtos[] = $dto;
        }

        $this->handler->handleMany($dtos);

        // Assert: Verify all three events were inserted
        $event1 = $this->eventRepository->findOneBy(['externalId' => 'multi-test-001']);
        $event2 = $this->eventRepository->findOneBy(['externalId' => 'multi-test-002']);
        $event3 = $this->eventRepository->findOneBy(['externalId' => 'multi-test-003']);

        $this->assertNotNull($event1, 'First event should be inserted');
        $this->assertNotNull($event2, 'Second event should be inserted');
        $this->assertNotNull($event3, 'Third event should be inserted');

        $this->assertSame('Event Number 1', $event1->getName());
        $this->assertSame('Event Number 2', $event2->getName());
        $this->assertSame('Event Number 3', $event3->getName());
    }

    public function testInvalidEventIsFiltered(): void
    {
        // Arrange: Create a DTO with invalid data (too short name and description)
        $dto = new EventDto();
        $dto->name = 'AB'; // Too short (minimum 3 characters for non-affiliates)
        $dto->description = 'Short'; // Too short (minimum 10 characters)
        $dto->startDate = new DateTimeImmutable('+1 week');
        $dto->endDate = new DateTimeImmutable('+1 week +1 hour');
        $dto->externalId = 'invalid-test-001';
        $dto->externalOrigin = 'test-parser';
        $dto->parserVersion = '1.0';

        $placeDto = new PlaceDto();
        $placeDto->name = 'Test Venue';
        $placeDto->street = '123 Street';

        $dto->place = $placeDto;

        // Act: Try to insert the invalid event
        $this->handler->handleOne($dto);

        // Assert: Verify the event was NOT inserted
        $events = $this->eventRepository->findBy(['externalId' => 'invalid-test-001']);

        $this->assertCount(0, $events, 'Invalid event should be filtered out and not inserted');
    }

    public function testPlaceAssociationDuringInsertion(): void
    {
        // Create event DTO with place
        $dto = new EventDto();
        $dto->name = 'Concert at MSG';
        $dto->description = 'A concert at Madison Square Garden';
        $dto->startDate = new DateTimeImmutable('+1 month');
        $dto->endDate = new DateTimeImmutable('+1 month +3 hours');
        $dto->externalId = 'place-assoc-test-001';
        $dto->externalOrigin = 'test-parser';
        $dto->parserVersion = '1.0';

        // Create a place DTO
        $placeDto = new PlaceDto();
        $placeDto->name = 'Madison Square Garden';
        $placeDto->street = '4 Pennsylvania Plaza';

        $dto->place = $this->inFrance($placeDto);

        // Act: Insert the event
        $this->handler->handleOne($dto);

        // Assert: Verify the event is inserted with a place
        $event = $this->eventRepository->findOneBy(['externalId' => 'place-assoc-test-001']);

        $this->assertNotNull($event, 'Event should be inserted');
        $this->assertNotNull($event->getPlace(), 'Event should have an associated place');
        $this->assertSame('Madison Square Garden', $event->getPlace()->getName());
        $this->assertSame('4 Pennsylvania Plaza', $event->getPlace()->getStreet());
    }

    public function testBatchInsertionPerformance(): void
    {
        // Arrange: Create a batch of 10 events
        $dtos = [];
        for ($i = 1; $i <= 10; ++$i) {
            $dto = new EventDto();
            $dto->name = 'Batch Event ' . $i;
            $dto->description = \sprintf('This is batch event number %d with sufficient description length', $i);
            $dto->startDate = new DateTimeImmutable(\sprintf('+%d days', $i));
            $dto->endDate = new DateTimeImmutable(\sprintf('+%d days +2 hours', $i));
            $dto->externalId = \sprintf('batch-test-%03d', $i);
            $dto->externalOrigin = 'test-parser';
            $dto->parserVersion = '1.0';

            $placeDto = new PlaceDto();
            $placeDto->name = 'Batch Venue ' . $i;
            $placeDto->street = 'Batch Street ' . $i;
            $dto->place = $this->inFrance($placeDto);

            $dtos[] = $dto;
        }

        // Act: Insert all events in one batch
        $startTime = microtime(true);
        $this->handler->handleMany($dtos);
        $duration = microtime(true) - $startTime;

        // Assert: Verify all events were inserted
        $insertedEvents = $this->eventRepository->createQueryBuilder('e')
            ->where('e.externalId LIKE :prefix')
            ->setParameter('prefix', 'batch-test-%')
            ->getQuery()
            ->getResult();

        $this->assertCount(10, $insertedEvents, 'All 10 events should be inserted');
        $this->assertLessThan(5.0, $duration, 'Batch insertion should complete in reasonable time');
    }

    public function testEventWithAllContactInformation(): void
    {
        // Arrange: Create event with full contact information
        $dto = new EventDto();
        $dto->name = 'Event with Contacts';
        $dto->description = 'This event has all contact information filled';
        $dto->startDate = new DateTimeImmutable('+3 weeks');
        $dto->endDate = new DateTimeImmutable('+3 weeks +4 hours');
        $dto->externalId = 'contacts-test-001';
        $dto->externalOrigin = 'test-parser';
        $dto->parserVersion = '1.0';
        $dto->phoneContacts = ['+1-555-0123', '+1-555-0124'];
        $dto->emailContacts = ['info@example.com', 'tickets@example.com'];
        $dto->websiteContacts = ['https://example.com', 'https://tickets.example.com'];

        $placeDto = new PlaceDto();
        $placeDto->name = 'Contact Test Venue';
        $placeDto->street = '999 Contact St';

        $dto->place = $this->inFrance($placeDto);

        // Act: Insert the event
        $this->handler->handleOne($dto);

        // Assert: Verify contact information was saved
        $event = $this->eventRepository->findOneBy(['externalId' => 'contacts-test-001']);

        $this->assertNotNull($event);
        $this->assertSame(['+1-555-0123', '+1-555-0124'], $event->getPhoneContacts());
        $this->assertSame(['info@example.com', 'tickets@example.com'], $event->getMailContacts());
        $this->assertSame(['https://example.com', 'https://tickets.example.com'], $event->getWebsiteContacts());
    }

    public function testEventTimestampsAreSet(): void
    {
        // Arrange: Create a new event
        $dto = new EventDto();
        $dto->name = 'Timestamp Test Event';
        $dto->description = 'Testing that timestamps are properly set on creation';
        $dto->startDate = new DateTimeImmutable('+4 weeks');
        $dto->endDate = new DateTimeImmutable('+4 weeks +1 hour');
        $dto->externalId = 'timestamp-test-001';
        $dto->externalOrigin = 'test-parser';
        $dto->parserVersion = '1.0';

        $placeDto = new PlaceDto();
        $placeDto->name = 'Timestamp Venue';
        $placeDto->street = '111 Time St';

        $dto->place = $this->inFrance($placeDto);

        // Act: Insert the event
        $beforeInsert = new DateTimeImmutable();
        $this->handler->handleOne($dto);
        $afterInsert = new DateTimeImmutable();

        // Assert: Verify timestamps are within expected range
        $event = $this->eventRepository->findOneBy(['externalId' => 'timestamp-test-001']);

        $this->assertNotNull($event);
        $this->assertNotNull($event->getCreatedAt(), 'Created timestamp should be set');
        $this->assertNotNull($event->getUpdatedAt(), 'Updated timestamp should be set');

        $createdAt = $event->getCreatedAt();
        $this->assertGreaterThanOrEqual($beforeInsert->getTimestamp(), $createdAt->getTimestamp());
        $this->assertLessThanOrEqual($afterInsert->getTimestamp(), $createdAt->getTimestamp());
    }

    public function testInsertEventWithTimesheets(): void
    {
        // Arrange: Create event DTO with timesheets
        $dto = new EventDto();
        $dto->name = 'Multi-day Festival';
        $dto->description = 'A festival with multiple time slots over several days';
        $dto->externalId = 'timesheet-test-001';
        $dto->externalOrigin = 'test-parser';
        $dto->parserVersion = '1.0';

        // Create timesheets
        $timesheet1 = new EventTimesheetDto();
        $timesheet1->startAt = new DateTimeImmutable('2024-06-15 10:00:00');
        $timesheet1->endAt = new DateTimeImmutable('2024-06-15 18:00:00');
        $timesheet1->hours = 'De 10h à 18h';

        $timesheet2 = new EventTimesheetDto();
        $timesheet2->startAt = new DateTimeImmutable('2024-06-16 12:00:00');
        $timesheet2->endAt = new DateTimeImmutable('2024-06-16 22:00:00');
        $timesheet2->hours = 'De 12h à 22h';

        $timesheet3 = new EventTimesheetDto();
        $timesheet3->startAt = new DateTimeImmutable('2024-06-17 14:00:00');
        $timesheet3->endAt = new DateTimeImmutable('2024-06-17 20:00:00');
        $timesheet3->hours = 'De 14h à 20h';

        $dto->timesheets = [$timesheet1, $timesheet2, $timesheet3];

        // startDate/endDate should be computed from timesheets
        $dto->startDate = new DateTimeImmutable('2024-06-15');
        $dto->endDate = new DateTimeImmutable('2024-06-17');

        $placeDto = new PlaceDto();
        $placeDto->name = 'Festival Grounds';
        $placeDto->street = '1 Festival Way';

        $dto->place = $this->inFrance($placeDto);

        // Act: Insert the event
        $this->handler->handleOne($dto);

        // Assert: Verify timesheets were saved
        $event = $this->eventRepository->findOneBy(['externalId' => 'timesheet-test-001']);

        $this->assertNotNull($event, 'Event should be inserted');
        $this->assertCount(3, $event->getTimesheets(), 'Event should have 3 timesheets');

        // Verify start/end dates are computed from timesheets (min/max)
        $this->assertEquals('2024-06-15', $event->getStartDate()->format('Y-m-d'), 'Start date should be min of timesheets');
        $this->assertEquals('2024-06-17', $event->getEndDate()->format('Y-m-d'), 'End date should be max of timesheets');

        // Verify timesheet data
        $timesheets = $event->getTimesheets()->toArray();
        $this->assertNull($timesheets[0]->getHours(), 'A plain slot is in the times');
        $this->assertSame('10:00', $timesheets[0]->getStartTime()?->format('H:i'));
        $this->assertSame('18:00', $timesheets[0]->getEndTime()?->format('H:i'));
        $this->assertEquals('2024-06-15 00:00:00', $timesheets[0]->getStartAt()->format('Y-m-d H:i:s'));
    }

    public function testUpdateEventTimesheetsReplacesExisting(): void
    {
        // Arrange: Create an event with timesheets
        $dto1 = new EventDto();
        $dto1->name = 'Evolving Event';
        $dto1->description = 'This event will have its timesheets updated';
        $dto1->externalId = 'timesheet-update-001';
        $dto1->externalOrigin = 'test-parser';
        $dto1->parserVersion = '1.0';
        $dto1->startDate = new DateTimeImmutable('2024-07-01');
        $dto1->endDate = new DateTimeImmutable('2024-07-02');

        $timesheet1 = new EventTimesheetDto();
        $timesheet1->startAt = new DateTimeImmutable('2024-07-01 10:00:00');
        $timesheet1->endAt = new DateTimeImmutable('2024-07-01 18:00:00');
        $timesheet1->hours = 'Original hours';

        $dto1->timesheets = [$timesheet1];

        $placeDto = new PlaceDto();
        $placeDto->name = 'Update Test Venue';
        $placeDto->street = '100 Update St';

        $dto1->place = $this->inFrance($placeDto);

        $this->handler->handleOne($dto1);

        // Act: Update with new timesheets
        $dto2 = new EventDto();
        $dto2->name = 'Evolving Event';
        $dto2->description = 'This event will have its timesheets updated';
        $dto2->externalId = 'timesheet-update-001';
        $dto2->externalOrigin = 'test-parser';
        $dto2->parserVersion = '1.0';
        $dto2->startDate = new DateTimeImmutable('2024-07-10');
        $dto2->endDate = new DateTimeImmutable('2024-07-12');

        $newTimesheet1 = new EventTimesheetDto();
        $newTimesheet1->startAt = new DateTimeImmutable('2024-07-10 09:00:00');
        $newTimesheet1->endAt = new DateTimeImmutable('2024-07-10 17:00:00');
        $newTimesheet1->hours = 'New hours day 1';

        $newTimesheet2 = new EventTimesheetDto();
        $newTimesheet2->startAt = new DateTimeImmutable('2024-07-12 11:00:00');
        $newTimesheet2->endAt = new DateTimeImmutable('2024-07-12 19:00:00');
        $newTimesheet2->hours = 'New hours day 2';

        $dto2->timesheets = [$newTimesheet1, $newTimesheet2];
        $dto2->place = $this->inFrance($placeDto);

        $this->handler->handleOne($dto2);

        // Assert: Verify timesheets were replaced
        $event = $this->eventRepository->findOneBy(['externalId' => 'timesheet-update-001']);

        $this->assertNotNull($event);
        $this->assertCount(2, $event->getTimesheets(), 'Old timesheets should be replaced with new ones');

        $timesheets = $event->getTimesheets()->toArray();
        $hours = array_map(static fn ($t) => $t->getHours(), $timesheets);
        $this->assertContains('New hours day 1', $hours);
        $this->assertContains('New hours day 2', $hours);
        $this->assertNotContains('Original hours', $hours);

        // Verify dates were recomputed
        $this->assertEquals('2024-07-10', $event->getStartDate()->format('Y-m-d'));
        $this->assertEquals('2024-07-12', $event->getEndDate()->format('Y-m-d'));
    }

    /**
     * Benchmark test for batch import of 50 events.
     *
     * This test simulates a realistic import scenario with:
     * - Pre-populated database (countries, cities, places, tags)
     * - Events with categories and themes (TagDto)
     * - Place matching that triggers the comparator
     *
     * Use this as a baseline for performance optimization.
     */
    public function testBatchImport50EventsBenchmark(): void
    {
        // ========================================
        // SETUP: Pre-populate database with realistic data
        // ========================================

        // Create country
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);

        // Create 5 cities
        $cities = [];
        $cityNames = ['Paris', 'Lyon', 'Marseille', 'Toulouse', 'Bordeaux'];
        foreach ($cityNames as $cityName) {
            $cities[$cityName] = CityFactory::createOne([
                'name' => $cityName,
                'country' => $country,
            ]);
        }

        // Create 200 existing places (40 per city) - these will trigger comparator matching
        // More places = more work for the PlaceComparator's fuzzy matching algorithm
        $placeTypes = ['Théâtre', 'Salle de Concert', 'Centre Culturel', 'Stade', 'Opéra',
            'Cinéma', 'Musée', 'Bibliothèque', 'Gymnase', 'Arena'];
        $placeVariations = ['Le %s', 'Grand %s', '%s Municipal', 'Nouveau %s'];
        foreach ($cities as $cityName => $city) {
            // Create base places
            foreach ($placeTypes as $placeType) {
                PlaceFactory::createOne([
                    'name' => $placeType . ' de ' . $cityName,
                    'city' => $city,
                    'country' => $country,
                ]);
                // Create variations to increase comparator workload
                foreach ($placeVariations as $variation) {
                    PlaceFactory::createOne([
                        'name' => \sprintf($variation, $placeType) . ' ' . $cityName,
                        'city' => $city,
                        'country' => $country,
                    ]);
                }
            }
        }

        // Create 10 tags for categories and themes
        $tagNames = ['Concert', 'Festival', 'Théâtre', 'Exposition', 'Conférence',
            'Sport', 'Famille', 'Gratuit', 'Plein air', 'Nocturne'];
        foreach ($tagNames as $tagName) {
            TagFactory::createOne(['name' => $tagName]);
        }

        // ========================================
        // ARRANGE: Create 50 EventDtos
        // ========================================

        $dtos = [];
        $venueVariations = [
            'Le %s',
            'Grand %s',
            '%s Municipal',
            'Nouveau %s',
            '%s International',
        ];

        for ($i = 1; $i <= 50; ++$i) {
            $dto = new EventDto();

            // Basic event data
            $dto->name = \sprintf('Événement Test #%d - Festival de Musique', $i);
            $dto->description = \sprintf(
                "Description détaillée de l'événement numéro %d. " .
                'Cet événement propose une programmation riche et variée ' .
                'pour tous les publics. Venez nombreux découvrir les artistes.',
                $i
            );
            $dto->startDate = new DateTimeImmutable(\sprintf('+%d days', ($i % 30) + 1));
            $dto->endDate = new DateTimeImmutable(\sprintf('+%d days +3 hours', ($i % 30) + 1));
            $dto->externalId = \sprintf('bench-50-event-%03d', $i);
            $dto->externalOrigin = 'benchmark-parser';
            $dto->parserVersion = '1.0';

            // Category (TagDto)
            $categoryName = $tagNames[$i % \count($tagNames)];
            $dto->category = TagDto::fromString($categoryName);

            // Themes (TagDto[]) - 2-3 themes per event
            $dto->themes = [
                TagDto::fromString($tagNames[($i + 1) % \count($tagNames)]),
                TagDto::fromString($tagNames[($i + 2) % \count($tagNames)]),
            ];
            if (0 === $i % 3) {
                $dto->themes[] = TagDto::fromString($tagNames[($i + 3) % \count($tagNames)]);
            }

            // Place with city reference - some will match existing places
            $placeDto = new PlaceDto();
            $cityIndex = $i % \count($cityNames);
            $cityName = $cityNames[$cityIndex];

            // Vary place names to test different matching scenarios:
            // - Some exact matches (same as existing)
            // - Some similar names (trigger fuzzy matching)
            // - Some completely new places
            if (0 === $i % 5) {
                // Exact match with existing place
                $placeDto->name = $placeTypes[$i % \count($placeTypes)] . ' de ' . $cityName;
            } elseif (0 === $i % 3) {
                // Similar name (fuzzy match candidate)
                $variation = $venueVariations[$i % \count($venueVariations)];
                $placeDto->name = \sprintf($variation, $placeTypes[$i % \count($placeTypes)]) . ' ' . $cityName;
            } else {
                // New unique place
                $placeDto->name = \sprintf('Lieu Unique %d - %s', $i, $cityName);
            }

            $placeDto->street = \sprintf('%d rue de la Paix', $i);

            // Add city reference
            $cityDto = new CityDto();
            $cityDto->name = $cityName;
            $countryDto = new CountryDto();
            $countryDto->code = 'FR';
            $cityDto->country = $countryDto;
            $placeDto->city = $cityDto;

            $dto->place = $this->inFrance($placeDto);

            $dtos[] = $dto;
        }

        // ========================================
        // ACT: Run the batch import with measurements
        // ========================================

        // Force garbage collection before measurement
        gc_collect_cycles();
        $memoryBefore = memory_get_usage(true);
        $startTime = microtime(true);

        $this->handler->handleMany($dtos);

        $duration = microtime(true) - $startTime;
        $memoryAfter = memory_get_usage(true);
        $peakMemory = memory_get_peak_usage(true);
        $memoryUsed = $memoryAfter - $memoryBefore;

        // ========================================
        // ASSERT: Verify results and output metrics
        // ========================================

        // Verify all events were inserted
        $insertedEvents = $this->eventRepository->createQueryBuilder('e')
            ->where('e.externalOrigin = :origin')
            ->setParameter('origin', 'benchmark-parser')
            ->getQuery()
            ->getResult();

        $this->assertCount(50, $insertedEvents, 'All 50 events should be inserted');

        // Verify some events have categories and themes
        $eventWithTags = $insertedEvents[0];
        $this->assertNotNull($eventWithTags->getSourceCategory(), 'Events should have categories');
        $this->assertGreaterThan(0, $eventWithTags->getThemes()->count(), 'Events should have themes');

        // Output performance metrics for baseline measurement
        $metrics = [
            'events_count' => \count($insertedEvents),
            'duration_seconds' => round($duration, 3),
            'duration_per_event_ms' => round(($duration / 50) * 1000, 2),
            'memory_used_mb' => round($memoryUsed / 1024 / 1024, 2),
            'peak_memory_mb' => round($peakMemory / 1024 / 1024, 2),
        ];

        // Print metrics to console (visible with -v flag)
        fwrite(\STDERR, "\n");
        fwrite(\STDERR, "╔══════════════════════════════════════════════════════════╗\n");
        fwrite(\STDERR, "║           BATCH IMPORT BENCHMARK RESULTS                 ║\n");
        fwrite(\STDERR, "╠══════════════════════════════════════════════════════════╣\n");
        fwrite(\STDERR, \sprintf("║  Events imported:        %4d                            ║\n", $metrics['events_count']));
        fwrite(\STDERR, \sprintf("║  Total duration:         %7.3f seconds                 ║\n", $metrics['duration_seconds']));
        fwrite(\STDERR, \sprintf("║  Per event:              %7.2f ms                      ║\n", $metrics['duration_per_event_ms']));
        fwrite(\STDERR, \sprintf("║  Memory used:            %7.2f MB                      ║\n", $metrics['memory_used_mb']));
        fwrite(\STDERR, \sprintf("║  Peak memory:            %7.2f MB                      ║\n", $metrics['peak_memory_mb']));
        fwrite(\STDERR, "╚══════════════════════════════════════════════════════════╝\n");
        fwrite(\STDERR, "\n");

        // Performance assertions (baseline thresholds - adjust after optimization)
        $this->assertLessThan(
            30.0,
            $duration,
            \sprintf('Batch import took %.2f seconds, expected < 30 seconds', $duration)
        );
    }

    /**
     * A venue imported from two sources with different external ids must resolve to a
     * single place via the normalized name-slug index (not the external-id pass).
     */
    public function testPlaceDeduplicatedByNameSlugAcrossDifferentExternalIds(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        // First import creates the place and records its normalized slug.
        $this->handler->handleOne($this->makeEventWithPlace('slug-evt-1', 'Le Bikini', 'place-A', 'sourceA'));

        // Second import: same venue and city, but a DIFFERENT external id/source, so the
        // external-id pass misses and resolution must fall to the indexed slug.
        $this->handler->handleOne($this->makeEventWithPlace('slug-evt-2', 'Le Bikini', 'place-B', 'sourceB'));

        $placeRepository = self::getContainer()->get(PlaceRepository::class);
        $this->assertSame(1, $placeRepository->count([]), 'The venue must be deduplicated into a single place');

        $place = $placeRepository->findOneBy([]);
        $this->assertNotNull($place);
        $this->assertTrue($place->hasNameSlug('bikini'), 'The normalized name slug should be stored');
        $this->assertCount(2, $place->getMetadatas(), 'Both source external ids should attach to the single place');
    }

    /**
     * Two surface forms of the same venue ("Le Bikini" / "BIKINI") normalize to the same
     * slug and must collapse to one place, even with no external id at all.
     */
    public function testPlaceDeduplicatedByNormalizedNameVariants(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $this->handler->handleOne($this->makeEventWithPlace('var-evt-1', 'Le Bikini'));
        $this->handler->handleOne($this->makeEventWithPlace('var-evt-2', 'BIKINI'));

        $placeRepository = self::getContainer()->get(PlaceRepository::class);
        $this->assertSame(1, $placeRepository->count([]), 'Name variants of the same venue must collapse to one place');
    }

    /**
     * Every spelling of a name has one slug, and a place named after its town has one: in a big city the fuzzy
     * fallback, capped, rarely holds the place, and each spelling was a place of its own.
     */
    public function testThePlaceSlugHoldsEverySpellingOfItsName(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $this->handler->handleOne($this->makeEventWithPlace('spelling-evt-1', "Église Saint-Honoré-d'Eylau"));
        $this->handler->handleOne($this->makeEventWithPlace('spelling-evt-2', "Eglise Saint-Honoré d'Eylau"));
        $this->handler->handleOne($this->makeEventWithPlace('town-evt', 'Toulouse'));

        $placeRepository = self::getContainer()->get(PlaceRepository::class);
        $this->assertSame(2, $placeRepository->count([]));
        [$church, $town] = $placeRepository->findBy([], ['id' => 'ASC']);
        $this->assertTrue($church->hasNameSlug('eglise saint honore d eylau'));
        $this->assertCount(1, $church->getNameSlugs(), 'Both spellings have one slug');
        $this->assertTrue($town->hasNameSlug('toulouse'));
    }

    /**
     * Genuinely different venues in the same city must NOT be merged (the slug index
     * narrows candidates but the comparator still guards against over-merging).
     */
    public function testDistinctPlacesAreNotDeduplicated(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $this->handler->handleOne($this->makeEventWithPlace('distinct-evt-1', 'Le Bikini'));
        $this->handler->handleOne($this->makeEventWithPlace('distinct-evt-2', 'Le Zénith'));

        $placeRepository = self::getContainer()->get(PlaceRepository::class);
        $this->assertSame(2, $placeRepository->count([]), 'Different venues in the same city must stay separate');
    }

    /**
     * A source may number an event and a venue alike (OpenAgenda does): each keeps an
     * exploration of its own, so neither verdict overwrites the other.
     */
    public function testAnEventAndAVenueSharingAnIdKeepTheirOwnExploration(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $this->handler->handleOne($this->makeEventWithPlace('4242', 'Le Bikini', '4242', 'slug-test-parser'));

        $this->assertSame(1, EventFactory::count(['externalId' => '4242']));
        $this->assertSame(1, ParserDataFactory::count(['externalId' => '4242', 'externalOrigin' => 'slug-test-parser']));
        $this->assertSame(1, ParserDataFactory::count(['externalId' => '4242', 'externalOrigin' => 'slug-test-parser:place']));
    }

    public function testARejectedVenueDoesNotRejectTheEventNumberedLikeIt(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        // Venue 77 has a name too short to be kept, which rejects the events held there
        $this->handler->handleOne($this->makeEventWithPlace('evt-at-77', 'X', '77', 'slug-test-parser'));
        $this->assertSame(0, EventFactory::count(['externalId' => 'evt-at-77']));

        // Event 77 is another event, held in a valid venue
        $this->handler->handleOne($this->makeEventWithPlace('77', 'Le Bikini', '88', 'slug-test-parser'));

        $this->assertSame(1, EventFactory::count(['externalId' => '77']), 'The venue numbered 77 has nothing to do with event 77');
        $venue = ParserDataFactory::find(['externalId' => '77', 'externalOrigin' => 'slug-test-parser:place']);
        $this->assertSame(Reject::BAD_PLACE_NAME | Reject::VALID, $venue->getReason(), 'The venue keeps its own verdict');
    }

    public function testARejectedEventDoesNotRejectTheVenueNumberedLikeIt(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        // Event 91 has no valid date, it is rejected
        $rejected = $this->makeEventWithPlace('91', 'Le Bikini', '12', 'slug-test-parser');
        $rejected->endDate = new DateTimeImmutable('-1 year');

        $this->handler->handleOne($rejected);
        $this->assertSame(0, EventFactory::count(['externalId' => '91']));

        // Venue 91 hosts another, valid event
        $this->handler->handleOne($this->makeEventWithPlace('evt-at-91', 'Le Zénith', '91', 'slug-test-parser'));

        $this->assertSame(1, EventFactory::count(['externalId' => 'evt-at-91']), 'Event 91 has nothing to do with venue 91');
    }

    public function testAnEventRejectedOnceIsImportedWhenTheSourceFixesIt(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $dto = $this->makeEventWithPlace('fixed-later', 'Le Bikini', 'bikini', 'slug-test-parser');
        $dto->description = 'Soon';

        $this->handler->handleOne($dto);
        $this->assertSame(0, EventFactory::count(['externalId' => 'fixed-later']));

        $dto = $this->makeEventWithPlace('fixed-later', 'Le Bikini', 'bikini', 'slug-test-parser');
        $this->handler->handleOne($dto);

        $this->assertSame(1, EventFactory::count(['externalId' => 'fixed-later']));
    }

    public function testAVenueFixedAtTheSourceNoLongerRejectsItsEvents(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $this->handler->handleOne($this->makeEventWithPlace('first-at-venue', 'X', 'venue-fixed-later', 'slug-test-parser'));
        $this->assertSame(0, EventFactory::count(['externalId' => 'first-at-venue']));

        // The source has named the venue properly since
        $this->handler->handleOne($this->makeEventWithPlace('next-at-venue', 'Le Bikini', 'venue-fixed-later', 'slug-test-parser'));

        $this->assertSame(1, EventFactory::count(['externalId' => 'next-at-venue']));
        $venue = ParserDataFactory::find(['externalId' => 'venue-fixed-later', 'externalOrigin' => 'slug-test-parser:place']);
        $this->assertSame(Reject::VALID, $venue->getReason());
    }

    public function testAnUnchangedRejectedEventStaysOut(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $dto = $this->makeEventWithPlace('still-bad', 'Le Bikini', 'bikini', 'slug-test-parser');
        $dto->description = 'Soon';

        $this->handler->handleOne($dto);

        $dto = $this->makeEventWithPlace('still-bad', 'Le Bikini', 'bikini', 'slug-test-parser');
        $dto->description = 'Soon';

        $this->handler->handleOne($dto);

        $this->assertSame(0, EventFactory::count(['externalId' => 'still-bad']));
        $exploration = ParserDataFactory::find(['externalId' => 'still-bad', 'externalOrigin' => 'slug-test-parser']);
        $this->assertSame(Reject::VALID | Reject::BAD_EVENT_DESCRIPTION | Reject::NO_NEED_TO_UPDATE, $exploration->getReason());
    }

    /**
     * What an imported event is comes from its tags as the back office maps them: its source's category, else its
     * themes. The source's own name stays its source category.
     */
    public function testAnImportedEventIsWhatItsTagsAreMappedTo(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);
        TagFactory::createOne(['name' => 'Concerts live', 'category' => Category::Concert]);
        TagFactory::createOne(['name' => 'Marionnette', 'category' => Category::Theatre]);

        $bySource = $this->makeEventWithPlace('category-by-source', 'Le Bikini');
        $bySource->category = TagDto::fromString('Concerts live');
        $byTheme = $this->makeEventWithPlace('category-by-theme', 'Le Bikini');
        $byTheme->category = TagDto::fromString('En ville');
        $byTheme->themes = [TagDto::fromString('Marionnette')];
        $unmapped = $this->makeEventWithPlace('category-unmapped', 'Le Bikini');
        $unmapped->category = TagDto::fromString('Sortir à deux');
        // Nor do its words say anything
        $unmapped->name = 'Le chevalier de Saint-George';
        // A source never chooses: only a member does
        $unmapped->chosenCategory = Category::Sport;
        foreach ([$bySource, $byTheme, $unmapped] as $dto) {
            $dto->fromData = 'test-parser';
        }

        $this->handler->handleMany([$bySource, $byTheme, $unmapped]);

        $this->assertSame(Category::Concert, EventFactory::find(['externalId' => 'category-by-source'])->getCategory());
        $this->assertSame('Concerts live', EventFactory::find(['externalId' => 'category-by-source'])->getSourceCategory()?->getName());
        $this->assertSame(Category::Theatre, EventFactory::find(['externalId' => 'category-by-theme'])->getCategory());
        $this->assertNull(EventFactory::find(['externalId' => 'category-unmapped'])->getCategory());
    }

    /**
     * The unique key on tag.name ignores case and accents: a source spelling an existing
     * tag its own way must get that tag, not a second one the index refuses (which rolled
     * the whole batch back, on every run).
     */
    public function testAnExistingTagIsFoundWhateverItsAccentsAndCase(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);
        $theatre = TagFactory::createOne(['name' => 'Théâtre']);

        $dto = $this->makeEventWithPlace('tag-accents', 'Le Bikini');
        $dto->category = TagDto::fromString('THEATRE');
        $dto->themes = [TagDto::fromString('theatre')];

        $this->handler->handleOne($dto);

        $event = EventFactory::find(['externalId' => 'tag-accents']);
        $this->assertSame($theatre->getId(), $event->getSourceCategory()?->getId());
        $this->assertSame([$theatre->getId()], $event->getThemes()->map(static fn ($tag) => $tag->getId())->getValues());
        $this->assertSame(1, TagFactory::count());
        $this->assertSame('Théâtre', TagFactory::find(['id' => $theatre->getId()])->getName(), 'The tag keeps its own spelling');
    }

    /**
     * The index also ignores trailing no-break spaces, which 49 production tags end with.
     */
    public function testAnExistingTagEndingWithANoBreakSpaceIsFound(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);
        $humour = TagFactory::createOne(['name' => "Humour\u{A0}"]);

        $dto = $this->makeEventWithPlace('tag-no-break-space', 'Le Bikini');
        $dto->category = TagDto::fromString('Humour');

        $this->handler->handleOne($dto);

        $this->assertSame($humour->getId(), EventFactory::find(['externalId' => 'tag-no-break-space'])->getSourceCategory()?->getId());
        $this->assertSame(1, TagFactory::count());
    }

    public function testSpellingsOfOneNewTagInABatchMakeOneTag(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $first = $this->makeEventWithPlace('tag-spelling-1', 'Le Bikini');
        $first->category = TagDto::fromString('Café-concert');

        $second = $this->makeEventWithPlace('tag-spelling-2', 'Le Zénith');
        $second->category = TagDto::fromString('CAFE-CONCERT');

        $this->handler->handleMany([$first, $second]);

        $this->assertSame(2, EventFactory::count(['externalId' => ['tag-spelling-1', 'tag-spelling-2']]));
        $this->assertSame(1, TagFactory::count());
        $this->assertSame('Café-concert', TagFactory::first()->getName());
    }

    /**
     * The event forms save through handleOne(), with the themes a user typed: "humour"
     * for the existing "Humour" failed on the unique key of tag.name (BY-NIGHTFR-68R).
     */
    public function testAThemeTypedInAnotherCaseGetsTheExistingTag(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);
        $humour = TagFactory::createOne(['name' => 'Humour']);

        $dto = $this->makeEventWithPlace('tag-form-theme', 'Le Bikini');
        $dto->category = TagDto::fromString('Spectacle');
        $dto->themes = [TagDto::fromString('humour')];

        $this->handler->handleOne($dto);

        $event = EventFactory::find(['externalId' => 'tag-form-theme']);
        $this->assertSame([$humour->getId()], $event->getThemes()->map(static fn ($tag) => $tag->getId())->getValues());
        $this->assertSame(2, TagFactory::count());
    }

    /**
     * Editing an event, the form sends its category with its id (TagDto::fromEntity()) and
     * the themes as typed: another spelling of the category is that tag (BY-NIGHTFR-693).
     */
    public function testAnEditedEventGetsItsCategoryForAnotherSpellingOfIt(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);
        $soiree = TagFactory::createOne(['name' => 'soirée']);

        $dto = $this->makeEventWithPlace('tag-form-edit', 'Le Bikini');
        $dto->category = TagDto::fromEntity($soiree);
        $dto->themes = [TagDto::fromString('Soirée'), TagDto::fromString('SOIREE')];

        $this->handler->handleOne($dto);

        $event = EventFactory::find(['externalId' => 'tag-form-edit']);
        $this->assertSame($soiree->getId(), $event->getSourceCategory()?->getId());
        $this->assertSame([$soiree->getId()], $event->getThemes()->map(static fn ($tag) => $tag->getId())->getValues());
        $this->assertSame(1, TagFactory::count());
    }

    public function testSpellingsOfOneNewTagInAnEventMakeOneTag(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $dto = $this->makeEventWithPlace('tag-form-spellings', 'Le Bikini');
        $dto->category = TagDto::fromString('Soirée');
        $dto->themes = [TagDto::fromString('soiree'), TagDto::fromString('Humour'), TagDto::fromString('humour ')];

        $this->handler->handleOne($dto);

        $event = EventFactory::find(['externalId' => 'tag-form-spellings']);
        $this->assertSame(2, TagFactory::count());
        $this->assertEqualsCanonicalizing(['Humour', 'Soirée'], $event->getThemes()->map(static fn ($tag) => $tag->getName())->getValues());
    }

    /**
     * Pau is the prefecture of the Pyrénées-Atlantiques and a hamlet of Savoie: each venue
     * lands in the Pau of its postal code, even when both come in the same batch.
     */
    public function testVenuesGoToTheNamesakeOfTheirPostalCode(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $hamlet = CityFactory::createOne(['name' => 'Pau', 'admin2Code' => '73', 'population' => 0, 'country' => $country]);
        $prefecture = CityFactory::createOne(['name' => 'Pau', 'admin2Code' => '64', 'population' => 82_697, 'country' => $country]);
        ZipCityFactory::createOne(['parent' => $prefecture, 'postalCode' => '64000', 'country' => $country]);

        $inPrefecture = $this->makeEventWithPlace('pau-64', 'Zénith de Pau', 'zenith-pau', 'slug-test-parser');
        \assert(null !== $inPrefecture->place?->city);
        $inPrefecture->place->city->name = 'Pau';
        $inPrefecture->place->city->postalCode = '64000';

        $inHamlet = $this->makeEventWithPlace('pau-73', 'Salle du hameau', 'salle-hameau', 'slug-test-parser');
        \assert(null !== $inHamlet->place?->city);
        $inHamlet->place->city->name = 'Pau';
        $inHamlet->place->city->postalCode = '73100';

        $this->handler->handleMany([$inHamlet, $inPrefecture]);

        $this->assertSame($prefecture->getId(), EventFactory::find(['externalId' => 'pau-64'])->getPlace()?->getCity()?->getId());
        $this->assertSame($hamlet->getId(), EventFactory::find(['externalId' => 'pau-73'])->getPlace()?->getCity()?->getId());
    }

    /**
     * A town the import cannot resolve leaves the place without a city: its postal code
     * and town name are then all that locate it, and two places of one name in two
     * départements stay two places.
     */
    public function testPlacesWithoutACityAreNotMergedAcrossTowns(): void
    {
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);

        $this->handler->handleOne($this->makeEventInUnknownTown('sdf-vendee', 'Salle des fêtes', 'Saint-Jean-de-Beugné', '85210'));
        $this->handler->handleOne($this->makeEventInUnknownTown('sdf-gard', 'Salle des fêtes', 'Saint-Jean-de-Serres', '30350'));
        $this->handler->handleOne($this->makeEventInUnknownTown('sdf-same-code', 'Salle des fêtes', 'Tuffalun', '85210'));

        $vendee = EventFactory::find(['externalId' => 'sdf-vendee'])->getPlace();
        $gard = EventFactory::find(['externalId' => 'sdf-gard'])->getPlace();
        $sameCode = EventFactory::find(['externalId' => 'sdf-same-code'])->getPlace();
        $this->assertNotNull($vendee);
        $this->assertNull($vendee->getCity(), 'The town is unknown to the city table');
        $this->assertNotSame($vendee->getId(), $gard?->getId(), 'Two départements, two places');
        $this->assertNotSame($vendee->getId(), $sameCode?->getId(), 'One postal code, two towns, two places');
        $this->assertSame('85210', PlaceFactory::find(['id' => $vendee->getId()])->getCityPostalCode(), 'The first place keeps its own address');
    }

    public function testAPlaceWithoutACityIsFoundAgainInItsTown(): void
    {
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);

        $this->handler->handleOne($this->makeEventInUnknownTown('sdf-1', 'Salle des fêtes', 'Tuffalun', '49700'));
        $this->handler->handleOne($this->makeEventInUnknownTown('sdf-2', 'Salle des Fêtes', 'TUFFALUN', '49700'));

        $this->assertSame(
            EventFactory::find(['externalId' => 'sdf-1'])->getPlace()?->getId(),
            EventFactory::find(['externalId' => 'sdf-2'])->getPlace()?->getId(),
        );
    }

    /**
     * The firewall turns away a venue in no country we serve: these places are in France.
     */
    private function inFrance(PlaceDto $place): PlaceDto
    {
        if (0 === CountryFactory::count(['id' => 'FR'])) {
            CountryFactory::france()->create();
        }

        $country = new CountryDto();
        $country->code = 'FR';

        $place->country = $place->city?->country ?? $country;

        return $place;
    }

    private function makeEventInUnknownTown(string $eventExternalId, string $placeName, string $town, string $postalCode): EventDto
    {
        $dto = $this->makeEventWithPlace($eventExternalId, $placeName);
        \assert(null !== $dto->place?->city);
        $dto->place->city->name = $town;
        $dto->place->city->postalCode = $postalCode;

        return $dto;
    }

    private function makeEventWithPlace(
        string $eventExternalId,
        string $placeName,
        ?string $placeExternalId = null,
        ?string $placeOrigin = null,
    ): EventDto {
        $country = new CountryDto();
        $country->code = 'FR';

        $city = new CityDto();
        $city->name = 'Toulouse';
        $city->country = $country;

        $place = new PlaceDto();
        $place->name = $placeName;
        $place->city = $city;
        $place->country = $country;
        $place->externalId = $placeExternalId;
        $place->externalOrigin = $placeOrigin;

        $dto = new EventDto();
        $dto->name = 'Concert at ' . $placeName;
        $dto->description = 'A concert happening at this venue later this week, come along.';
        $dto->startDate = new DateTimeImmutable('+1 week');
        $dto->endDate = new DateTimeImmutable('+1 week +3 hours');
        $dto->externalId = $eventExternalId;
        $dto->externalOrigin = 'slug-test-parser';
        $dto->parserVersion = '1.0';
        $dto->place = $place;

        return $dto;
    }

    /**
     * A batch that fails after the explorations were flushed but before the events were
     * merged must leave no trace: the retry (EventBatchHandler falls back to one message
     * at a time) would otherwise see the stored content hash, decide nothing changed and
     * drop the event for good. Messages queued meanwhile must not leave either.
     */
    public function testFailedBatchIsRolledBackAndCanBeRetried(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $container = self::getContainer();
        $container->set(EventEntityFactory::class, new FailOnceEventEntityFactory(new EventEntityFactory(
            $container->get(EntityProviderHandler::class),
            $container->get(EventImageDownloadScheduler::class),
            $container->get(EventContentHasher::class),
            $container->get(EventCategoryResolver::class),
            $container->get(ClockInterface::class),
        )));
        $imageTransport = $container->get('messenger.transport.image');
        $this->assertInstanceOf(InMemoryTransport::class, $imageTransport);

        $dto = $this->createRetriedEventDto();

        try {
            $this->handler->handleMany([$dto]);
            $this->fail('The simulated failure should have propagated');
        } catch (RuntimeException $e) {
            $this->assertSame(FailOnceEventEntityFactory::FAILURE_MESSAGE, $e->getMessage());
        }

        // Nothing of the failed batch survives: no exploration (hence no content hash for
        // the dedup gates to trust), no event, and no image download queued.
        $this->assertSame(0, ParserDataFactory::count(['externalId' => 'retry-001']));
        $this->assertSame(0, EventFactory::count(['externalId' => 'retry-001']));
        $this->assertCount(0, $imageTransport->getSent());

        // Retry the very same DTO, as EventBatchHandler does after a failed batch
        $this->handler->handleOne($dto);

        $this->assertSame(1, EventFactory::count(['externalId' => 'retry-001']));
        $parserData = ParserDataFactory::find(['externalId' => 'retry-001', 'externalOrigin' => 'retry-test']);
        $this->assertSame(Reject::VALID, $parserData->getReason());
        $this->assertNotNull($parserData->getContentHash());
        $this->assertCount(1, $imageTransport->getSent(), 'The image download is released once the batch is committed');
    }

    /**
     * The parser_history row written for the batch (the "Historiques" admin page) must say
     * which parser the events came from, in the terms the events keep (Event::$fromData).
     */
    public function testTheBatchHistoryRecordsTheSourceOfItsEvents(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $dtos = [];
        foreach (['history-1' => '+3 days', 'history-2' => '+4 days'] as $externalId => $date) {
            $dto = $this->createSessionEventDto($externalId, new DateTimeImmutable($date)->format('Y-m-d'));
            $dto->fromData = 'Open Agenda';
            $dtos[] = $dto;
        }

        $this->handler->handleManyCLI($dtos);

        $this->assertSame(1, ParserHistoryFactory::count());
        $history = ParserHistoryFactory::first();
        $this->assertSame(['Open Agenda'], $history->getFromData());
        $this->assertSame(2, $history->getNewEvents());
        $this->assertSame(0, $history->getUpdatedEvents());
    }

    /**
     * A batch is 50 messages from a single queue, so it normally comes from one parser, but
     * two parsers can share one: the boundary between two parsers of `app:events:import all`,
     * or two imports running at once. Every source is kept, once each, in first-seen order,
     * and a DTO without one (built by hand) adds nothing.
     */
    public function testTheBatchHistoryKeepsEverySourceOfAMixedBatch(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $batch = [
            ['mixed-1', 'Open Agenda', '+3 days'],
            ['mixed-2', 'Data Tourisme', '+4 days'],
            ['mixed-3', 'Open Agenda', '+5 days'],
            ['mixed-4', null, '+6 days'],
        ];
        $dtos = [];
        foreach ($batch as [$externalId, $fromData, $date]) {
            $dto = $this->createSessionEventDto($externalId, new DateTimeImmutable($date)->format('Y-m-d'));
            $dto->fromData = $fromData;
            $dtos[] = $dto;
        }

        $this->handler->handleManyCLI($dtos);

        $this->assertSame(['Open Agenda', 'Data Tourisme'], ParserHistoryFactory::first()->getFromData());
    }

    public function testABatchWithoutAnySourceRecordsNone(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $this->handler->handleManyCLI([$this->createSessionEventDto('sourceless-1', new DateTimeImmutable('+3 days')->format('Y-m-d'))]);

        $this->assertSame([], ParserHistoryFactory::first()->getFromData());
    }

    /**
     * After a failed batch, EventBatchHandler retries its messages one at a time through
     * handleOne(). The failure resets the history counters, and that reset must leave the
     * handler usable: it used to unset() a typed property, so the very next isStarted()
     * (the first exploration of the retry) threw instead of counting nothing.
     */
    public function testAFailedBatchLeavesTheHistoryReadyForTheOneByOneRetry(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $container = self::getContainer();
        $container->set(EventEntityFactory::class, new FailOnceEventEntityFactory(new EventEntityFactory(
            $container->get(EntityProviderHandler::class),
            $container->get(EventImageDownloadScheduler::class),
            $container->get(EventContentHasher::class),
            $container->get(EventCategoryResolver::class),
            $container->get(ClockInterface::class),
        )));

        $dto = $this->createRetriedEventDto();

        try {
            $this->handler->handleManyCLI([$dto]);
            $this->fail('The simulated failure should have propagated');
        } catch (RuntimeException $e) {
            $this->assertSame(FailOnceEventEntityFactory::FAILURE_MESSAGE, $e->getMessage());
        }

        // A failed batch leaves no history row behind
        $this->assertSame(0, ParserHistoryFactory::count());

        // The one-by-one retry goes through handleOne(), which writes no history of its own
        $this->handler->handleOne($dto);

        $this->assertSame(1, EventFactory::count(['externalId' => 'retry-001']));
        $this->assertSame(0, ParserHistoryFactory::count());
    }

    /**
     * Merging existing events reads their timesheets and themes: both must come from a
     * single batched query, not from one lazy load per event.
     */
    public function testMergingExistingEventsBatchLoadsTimesheetsAndThemes(): void
    {
        $container = self::getContainer();
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        $this->handler->handleMany($this->createEventDtosWithTimesheetsAndThemes('v1'));

        $queries = $container->get('doctrine.debug_data_holder');
        $this->assertInstanceOf(BacktraceDebugDataHolder::class, $queries);
        $queries->reset();

        // Same events, changed content: every one of them goes through the merge path
        $this->handler->handleMany($this->createEventDtosWithTimesheetsAndThemes('v2'));

        $selects = array_filter(
            array_column($queries->getData()['default'] ?? [], 'sql'),
            static fn (string $sql): bool => str_starts_with($sql, 'SELECT'),
        );
        $timesheetSelects = array_filter($selects, static fn (string $sql): bool => str_contains($sql, 'event_timesheet'));
        $themeSelects = array_filter($selects, static fn (string $sql): bool => str_contains($sql, 'event_tag'));

        $this->assertSame(5, EventFactory::count(['externalOrigin' => 'batch-load-test']));
        $this->assertCount(1, $timesheetSelects, 'Timesheets must be loaded with a single batched query');
        $this->assertCount(1, $themeSelects, 'Themes must be loaded with a single batched query');
    }

    public function testSiblingsWithDistinctExternalIdsAreGroupedIntoAFamily(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        // Two OpenAgenda uids, one per session of the same workshop
        $this->handler->handleMany([
            $this->createSessionEventDto('oa-1', '2026-10-03'),
            $this->createSessionEventDto('oa-2', '2026-10-10'),
        ]);

        $canonical = $this->eventRepository->findOneBy(['externalId' => 'oa-1']);
        $sibling = $this->eventRepository->findOneBy(['externalId' => 'oa-2']);
        $this->assertNotNull($canonical);
        $this->assertNotNull($sibling);
        $siblingId = $sibling->getId();

        $this->assertNotNull($canonical->getIdentityHash());
        $this->assertSame($canonical->getIdentityHash(), $sibling->getIdentityHash());
        $this->assertNull($canonical->getDuplicateOf(), 'The oldest row is the canonical');
        $this->assertSame($canonical->getId(), $sibling->getDuplicateOf()?->getId());
        $this->assertFalse($sibling->isIndexable(), 'Only the canonical is listed');

        // The canonical shows both sessions and spans them; the sibling keeps its own
        $this->assertSame(['2026-10-03' => null, '2026-10-10' => $siblingId], $this->timesheetSources($canonical));
        $this->assertSame('2026-10-03', $canonical->getStartDate()?->format('Y-m-d'));
        $this->assertSame('2026-10-10', $canonical->getEndDate()?->format('Y-m-d'));
        $this->assertSame(['2026-10-10' => null], $this->timesheetSources($sibling));

        // The sibling's session moves: the canonical follows
        $this->handler->handleMany([$this->createSessionEventDto('oa-2', '2026-10-11')]);

        $canonical = $this->eventRepository->findOneBy(['externalId' => 'oa-1']);
        $this->assertNotNull($canonical);
        $this->assertSame(['2026-10-03' => null, '2026-10-11' => $siblingId], $this->timesheetSources($canonical));
        $this->assertSame('2026-10-11', $canonical->getEndDate()?->format('Y-m-d'));

        // The canonical is re-imported: its own date is synced, the inherited one is kept
        $this->handler->handleMany([$this->createSessionEventDto('oa-1', '2026-10-04')]);

        $canonical = $this->eventRepository->findOneBy(['externalId' => 'oa-1']);
        $this->assertNotNull($canonical);
        $this->assertSame(['2026-10-04' => null, '2026-10-11' => $siblingId], $this->timesheetSources($canonical));
        $this->assertSame('2026-10-04', $canonical->getStartDate()?->format('Y-m-d'));
        $this->assertSame('2026-10-11', $canonical->getEndDate()?->format('Y-m-d'));
    }

    public function testUnchangedSessionsKeepTheirRowsAcrossImports(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);

        // Two sessions on the same day, told apart by their times
        $workshop = function (string $afternoonStart, string $description) {
            $dto = $this->createSessionEventDto('oa-1', '2026-10-03');
            $dto->description = $description;

            $afternoon = new EventTimesheetDto();
            $afternoon->startAt = new DateTimeImmutable('2026-10-03 14:00:00');
            $afternoon->endAt = new DateTimeImmutable('2026-10-03 16:00:00');
            $afternoon->startTime = new DateTimeImmutable($afternoonStart);
            $dto->timesheets[] = $afternoon;

            return $dto;
        };

        $this->handler->handleOne($workshop('14:00', 'Un atelier de poterie pour découvrir le tour, ouvert à tous les niveaux.'));

        $event = $this->eventRepository->findOneBy(['externalId' => 'oa-1']);
        $this->assertNotNull($event);
        $rowIds = $this->timesheetIdsByStartTime($event);
        $this->assertSame(['14:00', '20:30'], array_keys($rowIds), 'Same day, two sessions: two rows');

        // The description changes, the sessions do not: their rows survive untouched even
        // though the source sends a time of day and the rows are stored as dates
        $this->handler->handleOne($workshop('14:00', 'Un atelier de poterie pour découvrir le tour, désormais ouvert aux enfants.'));

        $event = $this->eventRepository->findOneBy(['externalId' => 'oa-1']);
        $this->assertNotNull($event);
        $this->assertSame($rowIds, $this->timesheetIdsByStartTime($event), 'Unchanged sessions keep their rows');

        // One session's time changes: only that row is replaced
        $this->handler->handleOne($workshop('15:00', 'Un atelier de poterie pour découvrir le tour, désormais ouvert aux enfants.'));

        $event = $this->eventRepository->findOneBy(['externalId' => 'oa-1']);
        $this->assertNotNull($event);
        $newRowIds = $this->timesheetIdsByStartTime($event);
        $this->assertSame(['15:00', '20:30'], array_keys($newRowIds));
        $this->assertSame($rowIds['20:30'], $newRowIds['20:30'], 'The untouched session keeps its row');
    }

    /**
     * A Firewall or parser version bump sends every event a source still lists through the merge again (the monthly
     * full import of 2026-10-05 rewrote 76k of them): unchanged content must leave the row alone, or each one is
     * purged from Cloudflare and re-indexed for nothing.
     */
    public function testReimportingUnchangedContentLeavesTheEventUntouched(): void
    {
        $country = CountryFactory::createOne(['id' => 'FR', 'name' => 'France']);
        CityFactory::createOne(['name' => 'Toulouse', 'country' => $country]);
        $this->handler->handleOne($this->createSessionEventDto('oa-1', '2026-10-03'));

        $event = EventFactory::find(['externalId' => 'oa-1']);
        $event->setUpdatedAt(new DateTimeImmutable('2020-01-01 00:00:00'));
        save($event);
        // The Firewall's verdicts are out of date: the event is judged and merged again
        $exploration = ParserDataFactory::find(['externalId' => 'oa-1', 'externalOrigin' => 'openagenda']);
        $exploration->setFirewallVersion('0.9');
        save($exploration);

        $this->handler->handleOne($this->createSessionEventDto('oa-1', '2026-10-03'));

        $this->assertSame(Firewall::VERSION, ParserDataFactory::find(['externalId' => 'oa-1', 'externalOrigin' => 'openagenda'])->getFirewallVersion(), 'judged again');
        $this->assertEquals(new DateTimeImmutable('2020-01-01 00:00:00'), EventFactory::find(['externalId' => 'oa-1'])->getUpdatedAt());
    }

    /**
     * @return array<string, int|null> timesheet id by start time, in time order
     */
    private function timesheetIdsByStartTime(Event $event): array
    {
        $ids = [];
        foreach ($event->getTimesheets() as $timesheet) {
            $ids[(string) $timesheet->getStartTime()?->format('H:i')] = $timesheet->getId();
        }

        ksort($ids);

        return $ids;
    }

    /**
     * One OpenAgenda record of the same workshop: same title, description and venue,
     * its own uid and its own single session.
     */
    private function createSessionEventDto(string $externalId, string $date): EventDto
    {
        $dto = new EventDto();
        $dto->name = 'Atelier poterie';
        $dto->description = 'Un atelier de poterie pour découvrir le tour, ouvert à tous les niveaux.';
        $dto->externalId = $externalId;
        $dto->externalOrigin = 'openagenda';
        $dto->parserVersion = '1.0';
        $dto->source = 'https://openagenda.com/atelier/events/' . $externalId;
        $dto->startDate = new DateTimeImmutable($date);
        $dto->endDate = new DateTimeImmutable($date);

        $timesheet = new EventTimesheetDto();
        $timesheet->startAt = new DateTimeImmutable($date . ' 20:30:00');
        $timesheet->endAt = new DateTimeImmutable($date . ' 22:30:00');
        $timesheet->startTime = new DateTimeImmutable('20:30');

        $dto->timesheets = [$timesheet];

        $placeDto = new PlaceDto();
        $placeDto->name = 'Le Bikini';
        $placeDto->street = 'Rue Théodore Monod';
        $placeDto->externalId = 'loc-1';
        $placeDto->externalOrigin = 'openagenda';

        $cityDto = new CityDto();
        $cityDto->name = 'Toulouse';

        $countryDto = new CountryDto();
        $countryDto->code = 'FR';

        $cityDto->country = $countryDto;
        $placeDto->city = $cityDto;
        $placeDto->country = $countryDto;

        $dto->place = $placeDto;

        return $dto;
    }

    /**
     * The event's timesheet dates, each with the id of the sibling it was inherited
     * from (null for the event's own rows).
     *
     * @return array<string, int|null>
     */
    private function timesheetSources(Event $event): array
    {
        $sources = [];
        foreach ($event->getTimesheets() as $timesheet) {
            $sources[(string) $timesheet->getStartAt()?->format('Y-m-d')] = $timesheet->getSourceEvent()?->getId();
        }

        ksort($sources);

        return $sources;
    }

    private function createRetriedEventDto(): EventDto
    {
        $dto = new EventDto();
        $dto->name = 'Concert de rattrapage';
        $dto->description = 'Une description suffisamment longue pour passer le firewall sans souci.';
        $dto->startDate = new DateTimeImmutable('+3 days');
        $dto->endDate = new DateTimeImmutable('+3 days +2 hours');
        $dto->externalId = 'retry-001';
        $dto->externalOrigin = 'retry-test';
        $dto->parserVersion = '1.0';
        $dto->imageUrl = 'https://example.com/affiche.jpg';

        $placeDto = new PlaceDto();
        $placeDto->name = 'Le Bikini';
        $placeDto->street = 'Rue Théodore Monod';

        $cityDto = new CityDto();
        $cityDto->name = 'Toulouse';

        $countryDto = new CountryDto();
        $countryDto->code = 'FR';

        $cityDto->country = $countryDto;
        $placeDto->city = $cityDto;
        $placeDto->country = $countryDto;

        $dto->place = $placeDto;

        return $dto;
    }

    /**
     * @return EventDto[]
     */
    private function createEventDtosWithTimesheetsAndThemes(string $version): array
    {
        $dtos = [];
        for ($i = 1; $i <= 5; ++$i) {
            $dto = new EventDto();
            $dto->name = \sprintf('Festival %d', $i);
            $dto->description = \sprintf('Description %s du festival numéro %d, assez longue pour le firewall.', $version, $i);
            $dto->startDate = new DateTimeImmutable(\sprintf('+%d days', $i));
            $dto->endDate = new DateTimeImmutable(\sprintf('+%d days', $i + 1));
            $dto->externalId = \sprintf('batch-load-%03d', $i);
            $dto->externalOrigin = 'batch-load-test';
            $dto->parserVersion = '1.0';
            $dto->category = TagDto::fromString('Concert');
            $dto->themes = [TagDto::fromString('Musique'), TagDto::fromString('Plein air')];

            foreach ([0, 1] as $day) {
                $timesheet = new EventTimesheetDto();
                $timesheet->startAt = new DateTimeImmutable(\sprintf('+%d days', $i + $day));
                $timesheet->endAt = new DateTimeImmutable(\sprintf('+%d days', $i + $day));
                $timesheet->hours = '20h00';
                $dto->timesheets[] = $timesheet;
            }

            $placeDto = new PlaceDto();
            $placeDto->name = \sprintf('Scène %d', $i);
            $placeDto->street = \sprintf('%d allée des Fêtes', $i);

            $cityDto = new CityDto();
            $cityDto->name = 'Toulouse';
            $countryDto = new CountryDto();
            $countryDto->code = 'FR';
            $cityDto->country = $countryDto;
            $placeDto->city = $cityDto;
            $placeDto->country = $countryDto;
            $dto->place = $placeDto;

            $dtos[] = $dto;
        }

        return $dtos;
    }
}
