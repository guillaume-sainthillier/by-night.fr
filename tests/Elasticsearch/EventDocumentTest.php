<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Elasticsearch;

use App\Entity\Country;
use App\Entity\Event;
use App\Entity\EventTimesheet;
use App\Entity\Place;
use App\Enum\Category;
use App\Tests\AppKernelTestCase;
use DateTimeImmutable;
use FOS\ElasticaBundle\Serializer\Callback;
use Silarhi\TimeBundle\Calendar\AppCalendar;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The event document as config/packages/fos_elastica.yaml has it built: one entry per session,
 * and every field serialized even when it is null.
 */
final class EventDocumentTest extends AppKernelTestCase
{
    private const array GROUPS = ['groups' => ['elasticsearch:event:details']];

    public function testSessionsAreIndexedOnePerTimesheetInChronologicalOrder(): void
    {
        $event = new Event();
        $event->setName('Atelier poterie');
        $event->setStartDate(new DateTimeImmutable('2026-10-03'));
        $event->setEndDate(new DateTimeImmutable('2026-10-10'));
        $event->addTimesheet($this->sessionOn('2026-10-10'));
        $event->addTimesheet($this->sessionOn('2026-10-03'));

        $document = $this->normalizer()->normalize($event, null, self::GROUPS);

        self::assertIsArray($document);
        self::assertSame('2026-10-03', $document['startDate']);
        self::assertSame(
            [
                ['startAt' => '2026-10-03', 'endAt' => '2026-10-03'],
                ['startAt' => '2026-10-10', 'endAt' => '2026-10-10'],
            ],
            $document['sessions'],
        );
    }

    public function testAnEventWithoutTimesheetsIsIndexedAsOneSessionSpanningItsRange(): void
    {
        $event = new Event();
        $event->setName('Exposition');
        $event->setStartDate(new DateTimeImmutable('2026-09-01'));
        $event->setEndDate(new DateTimeImmutable('2026-12-31'));

        $document = $this->normalizer()->normalize($event, null, self::GROUPS);

        self::assertIsArray($document);
        self::assertSame([['startAt' => '2026-09-01', 'endAt' => '2026-12-31']], $document['sessions']);
    }

    /**
     * Elasticsearch refuses a document of more than 10,000 nested objects: past INDEXED_SESSIONS, the document holds the
     * first ones still to come, or the last ones once fewer are left.
     */
    public function testTheSessionsIndexedAreCappedFromTheFirstToCome(): void
    {
        $limit = Event::INDEXED_SESSIONS;
        $event = new Event();
        $event->setName('Visite guidée');
        for ($day = -10; $day < $limit + 5; ++$day) {
            $event->addTimesheet($this->sessionOn(\sprintf('%+d days', $day)));
        }

        $sessions = $this->normalizer()->normalize($event, null, self::GROUPS)['sessions'] ?? null;

        self::assertIsArray($sessions);
        self::assertCount($limit, $sessions);
        self::assertSame(AppCalendar::get()->today()->format('Y-m-d'), $sessions[0]['startAt']);

        $over = new Event();
        $over->setName('Visite guidée');
        for ($day = 1; $day <= $limit + 5; ++$day) {
            $over->addTimesheet($this->sessionOn(\sprintf('-%d days', $day)));
        }

        $sessions = $this->normalizer()->normalize($over, null, self::GROUPS)['sessions'] ?? null;
        self::assertIsArray($sessions);
        self::assertCount($limit, $sessions);
        self::assertSame(new DateTimeImmutable('-1 day')->format('Y-m-d'), $sessions[$limit - 1]['startAt'], 'The last ones once all are over');
    }

    public function testTheCategoryIsIndexedByItsSlug(): void
    {
        $event = new Event();
        $event->setCategory(Category::Market);

        $document = $this->normalizer()->normalize($event, null, self::GROUPS);

        self::assertIsArray($document);
        self::assertSame('marche', $document['categorySlug']);
    }

    /**
     * The agenda filters on the lowest price, read from the prices when they are set: an import, a member's form and the
     * admin all set them.
     */
    public function testTheStartingPriceIsIndexedFromThePrices(): void
    {
        $event = new Event();
        $event->setPrices('Tarif plein : 27€ | Tarif réduit : 24,50 € | Invitation : 0€');

        $document = $this->normalizer()->normalize($event, null, self::GROUPS);

        self::assertIsArray($document);
        self::assertSame(24.5, $document['startingPrice']);

        $event->setPrices('Sur inscription');
        self::assertNull($event->getStartingPrice(), 'Unknown, not free');
    }

    /**
     * An indexed event is sent as an update merged into the stored document, so a field that
     * became null has to be part of the document as null: left out, the merge would keep the
     * value the field had, and a deleted category or a removed place would stay searchable.
     */
    public function testAFieldThatBecameNullIsStillPartOfTheDocument(): void
    {
        $event = new Event();
        $event->setName('Concert sans lieu');
        $event->setStartDate(new DateTimeImmutable('2026-11-05'));
        $event->setEndDate(new DateTimeImmutable('2026-11-05'));

        $callback = self::getContainer()->get('fos_elastica.index.event.serializer.callback');
        self::assertInstanceOf(Callback::class, $callback);
        $document = json_decode($callback->serialize($event), true);

        self::assertIsArray($document);
        foreach (['description', 'category', 'categorySlug', 'place', 'placeName', 'placeCity', 'type'] as $field) {
            self::assertArrayHasKey($field, $document, \sprintf('"%s" must be sent so the update clears it', $field));
            self::assertNull($document[$field]);
        }
    }

    /**
     * The country filter of the agenda reads place.country.id, a keyword holding the code as stored: an event has no
     * country of its own in the document (the index used to map one nothing filled).
     */
    public function testTheCountryIsTheOneOfThePlaceAsStored(): void
    {
        $event = new Event();
        $event->setName('Concert');
        $event->setPlace(new Place()->setName('Zénith')->setCountry(new Country()->setId('FR')));

        $document = $this->normalizer()->normalize($event, null, self::GROUPS);

        self::assertIsArray($document);
        self::assertSame(['id' => 'FR'], $document['place']['country']);
        self::assertArrayNotHasKey('country', $document);
    }

    private function normalizer(): NormalizerInterface
    {
        $normalizer = self::getContainer()->get('serializer');
        self::assertInstanceOf(NormalizerInterface::class, $normalizer);

        return $normalizer;
    }

    private function sessionOn(string $date): EventTimesheet
    {
        return new EventTimesheet()
            ->setStartAt(new DateTimeImmutable($date))
            ->setEndAt(new DateTimeImmutable($date));
    }
}
