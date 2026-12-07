<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Stats;

use App\Elasticsearch\Message\ReplaceManyDocuments;
use App\Entity\Place;
use App\Factory\CityFactory;
use App\Factory\EventFactory;
use App\Factory\PlaceFactory;
use App\Factory\TagFactory;
use App\Factory\UpcomingCategoryFactory;
use App\Stats\UpcomingEventCounter;
use App\Tests\AppKernelTestCase;
use DateTimeImmutable;
use Elastica\Index;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

use function Zenstruck\Foundry\Persistence\refresh;
use function Zenstruck\Foundry\Persistence\save;

final class UpcomingEventCounterTest extends AppKernelTestCase
{
    use CountsUpcomingEvents;

    private UpcomingEventCounter $counter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->counter = self::counter();
    }

    public function testOnlyThePublishedEventsToComeAreCounted(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $france = $toulouse->getCountry();
        $lyon = CityFactory::createOne(['name' => 'Lyon', 'country' => $france]);
        $empty = CityFactory::createOne(['name' => 'Empty', 'country' => $france]);
        $tomorrow = new DateTimeImmutable('tomorrow');
        $inToulouse = PlaceFactory::createOne(['city' => $toulouse, 'country' => $france]);
        $alsoInToulouse = PlaceFactory::createOne(['city' => $toulouse, 'country' => $france]);
        $inLyon = PlaceFactory::createOne(['city' => $lyon, 'country' => $france]);
        $published = EventFactory::new()->withDates($tomorrow)->many(2)->create(['place' => $inToulouse])[0];
        EventFactory::new()->withDates($tomorrow)->create(['place' => $alsoInToulouse]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $inLyon]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $inLyon, 'draft' => true]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $inLyon, 'duplicateOf' => $published]);
        EventFactory::new()->withDates(new DateTimeImmutable('-10 days'))->create(['place' => $inLyon]);
        // Already started, not over yet
        EventFactory::new()->withDates(new DateTimeImmutable('-3 days'), $tomorrow)->create(['place' => $inLyon]);

        $this->counter->refresh();

        self::assertSame([2, 1, 2], array_map(static fn ($place): int => refresh($place)->getUpcomingEvents(), [$inToulouse, $alsoInToulouse, $inLyon]));
        self::assertSame([3, 2, 0], array_map(static fn ($city): int => refresh($city)->getUpcomingEvents(), [$toulouse, $lyon, $empty]));
        self::assertSame(5, refresh($france)->getUpcomingEvents());
    }

    public function testTheCountsGoBackToZeroWhenTheLastEventIsUnpublished(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $france = $toulouse->getCountry();
        $place = PlaceFactory::createOne(['city' => $toulouse, 'country' => $france]);
        $event = EventFactory::new()->withDates(new DateTimeImmutable('tomorrow'))->create(['place' => $place]);
        $this->counter->refresh();
        self::assertSame(1, refresh($place)->getUpcomingEvents());

        $event->setDraft(true);
        save($event);
        $this->counter->refresh();

        self::assertSame(0, refresh($place)->getUpcomingEvents());
        self::assertSame(0, refresh($toulouse)->getUpcomingEvents());
        self::assertSame(0, refresh($france)->getUpcomingEvents());
    }

    public function testOnlyTheCountsThatChangedAreWritten(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $lyon = CityFactory::createOne(['name' => 'Lyon', 'country' => $toulouse->getCountry()]);
        $tomorrow = new DateTimeImmutable('tomorrow');
        $inToulouse = PlaceFactory::createOne(['city' => $toulouse, 'country' => $toulouse->getCountry()]);
        $inLyon = PlaceFactory::createOne(['city' => $lyon, 'country' => $toulouse->getCountry()]);
        $concert = TagFactory::createOne(['name' => 'Concert']);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $inToulouse, 'sourceCategory' => $concert, 'themes' => []]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $inLyon, 'sourceCategory' => $concert, 'themes' => []]);

        // The category counts are rewritten each time: Toulouse, Lyon and France
        self::assertSame(['countries' => 1, 'cities' => 2, 'places' => 2, 'categories' => 3, 'tags' => 1], $this->counter->refresh());
        self::assertSame(['countries' => 0, 'cities' => 0, 'places' => 0, 'categories' => 3, 'tags' => 0], $this->counter->refresh());

        EventFactory::new()->withDates($tomorrow)->create(['place' => $inLyon, 'sourceCategory' => $concert, 'themes' => []]);

        self::assertSame(['countries' => 1, 'cities' => 1, 'places' => 1, 'categories' => 3, 'tags' => 1], $this->counter->refresh());
        self::assertSame(2, refresh($inLyon)->getUpcomingEvents());
        self::assertSame(1, refresh($inToulouse)->getUpcomingEvents());
    }

    public function testRecountingVenuesLeavesTheOtherZonesAsTheyWere(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $france = $toulouse->getCountry();
        $lyon = CityFactory::createOne(['name' => 'Lyon', 'country' => $france]);
        $tomorrow = new DateTimeImmutable('tomorrow');
        $inToulouse = PlaceFactory::createOne(['city' => $toulouse, 'country' => $france]);
        $alsoInToulouse = PlaceFactory::createOne(['city' => $toulouse, 'country' => $france]);
        $inLyon = PlaceFactory::createOne(['city' => $lyon, 'country' => $france]);
        $concert = TagFactory::createOne(['name' => 'Concert']);
        $moved = EventFactory::new()->withDates($tomorrow)->create(['place' => $inToulouse, 'sourceCategory' => $concert]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $alsoInToulouse, 'sourceCategory' => $concert]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $inLyon, 'sourceCategory' => $concert]);
        $paris = CityFactory::createOne(['name' => 'Paris', 'country' => $france]);
        $inParis = PlaceFactory::createOne(['city' => $paris, 'country' => $france]);
        $this->counter->refresh();

        // Moved from Toulouse to Lyon, one more in Lyon, and one in Paris whose venue is not recounted
        $moved->setPlace($inLyon);
        save($moved);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $inLyon, 'sourceCategory' => $concert]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $inParis, 'sourceCategory' => null]);

        self::assertSame(
            ['countries' => 1, 'cities' => 2, 'places' => 2, 'categories' => 3],
            $this->counter->refreshPlaces([(int) $inToulouse->getId(), (int) $inLyon->getId()]),
        );
        self::assertSame([0, 1, 3, 0], array_map(static fn ($place): int => refresh($place)->getUpcomingEvents(), [$inToulouse, $alsoInToulouse, $inLyon, $inParis]));
        self::assertSame([1, 3, 0], array_map(static fn ($city): int => refresh($city)->getUpcomingEvents(), [$toulouse, $lyon, $paris]));
        self::assertSame(4, refresh($france)->getUpcomingEvents());
        $categoryCounts = [];
        foreach (UpcomingCategoryFactory::findBy(['tag' => $concert]) as $row) {
            $categoryCounts[(string) ($row->getCity() ?? $row->getCountry())?->getName()] = $row->getEvents();
        }

        ksort($categoryCounts);
        self::assertSame(['France' => 4, 'Lyon' => 3, 'Toulouse' => 1], $categoryCounts);
    }

    public function testRecountingNoVenueWritesNothing(): void
    {
        self::assertSame(['countries' => 0, 'cities' => 0, 'places' => 0, 'categories' => 0], $this->counter->refreshPlaces([]));
    }

    /**
     * The counts are written by SQL, which the search index never hears of: the venues whose count changed are written
     * there again, the count ranking them in the search. Those without a page are not in the index.
     */
    public function testTheVenuesWhoseCountChangedAreReindexed(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $tomorrow = new DateTimeImmutable('tomorrow');
        $opening = PlaceFactory::createOne(['city' => $toulouse, 'country' => $toulouse->getCountry()]);
        $unchanged = PlaceFactory::createOne(['city' => $toulouse, 'country' => $toulouse->getCountry()]);
        $nowhere = PlaceFactory::createOne(['city' => null, 'country' => null]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $unchanged]);
        $this->counter->refresh();
        EventFactory::new()->withDates($tomorrow)->create(['place' => $opening]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $nowhere]);
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();

        $this->counter->refresh();

        $index = self::getContainer()->get('fos_elastica.index.place');
        self::assertInstanceOf(Index::class, $index);
        $replaced = array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent()),
            static fn (object $message): bool => $message instanceof ReplaceManyDocuments && $index->getName() === $message->getIndexName(),
        ));
        self::assertCount(1, $replaced);
        self::assertInstanceOf(ReplaceManyDocuments::class, $replaced[0]);
        self::assertSame(Place::class, $replaced[0]->getEntityClass());
        self::assertSame([$opening->getId()], $replaced[0]->getEntityIds());
    }

    /**
     * What the back office sorts the tags by: the published events to come naming the tag, as category or theme, once
     * each.
     */
    public function testTheEventsToComeOfEachTagAreCounted(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $place = PlaceFactory::createOne(['city' => $toulouse, 'country' => $toulouse->getCountry()]);
        $tomorrow = new DateTimeImmutable('tomorrow');
        $jazz = TagFactory::createOne(['name' => 'Jazz']);
        $concert = TagFactory::createOne(['name' => 'Concert']);
        $unused = TagFactory::createOne(['name' => 'Opéra']);
        // Both ways at once: counted once
        EventFactory::new()->withDates($tomorrow)->create(['place' => $place, 'sourceCategory' => $jazz, 'themes' => [$jazz, $concert]]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $place, 'sourceCategory' => $concert, 'themes' => []]);
        EventFactory::new()->withDates($tomorrow)->create(['place' => $place, 'sourceCategory' => $jazz, 'themes' => [], 'draft' => true]);
        EventFactory::new()->withDates(new DateTimeImmutable('-10 days'))->create(['place' => $place, 'sourceCategory' => $jazz, 'themes' => []]);

        $this->counter->refresh();

        self::assertSame([1, 2, 0], array_map(static fn ($tag): int => refresh($tag)->getUpcomingEvents(), [$jazz, $concert, $unused]));
    }
}
