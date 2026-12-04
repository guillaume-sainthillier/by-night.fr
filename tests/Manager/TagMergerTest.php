<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Manager;

use App\Elasticsearch\Message\DeleteManyDocumentsByIdentifiers;
use App\Elasticsearch\Message\RefreshEventDocuments;
use App\Elasticsearch\Message\ReplaceManyDocuments;
use App\Entity\Event;
use App\Entity\Tag;
use App\Factory\EventFactory;
use App\Factory\MergedTagFactory;
use App\Factory\TagFactory;
use App\Factory\UpcomingCategoryFactory;
use App\Manager\TagMerger;
use App\Repository\MergedTagRepository;
use App\Tests\AppKernelTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * "Concerts" (101 events) into "Concert" (28,066), "hip hop...." into "hip hop", named "Hip hop".
 */
final class TagMergerTest extends AppKernelTestCase
{
    private Tag $concert;

    private Tag $concerts;

    /** Category "Concerts", theme "Concert" */
    private Event $both;

    /** Theme "Concerts" and "Concert" */
    private Event $twice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->concert = TagFactory::createOne(['name' => 'Concert']);
        $this->concerts = TagFactory::createOne(['name' => 'Concerts']);
        EventFactory::createMany(2, ['category' => $this->concert, 'themes' => []]);
        $this->both = EventFactory::createOne(['category' => $this->concerts, 'themes' => [$this->concert]]);
        $this->twice = EventFactory::createOne(['category' => null, 'themes' => [$this->concerts, $this->concert]]);
    }

    public function testTheMostUsedSpellingTakesTheEventsOfTheOthers(): void
    {
        $this->merger()->apply($this->merger()->plan());

        self::assertSame(0, TagFactory::count(['name' => 'Concerts']));
        self::assertSame($this->concert->getId(), EventFactory::find(['id' => $this->both->getId()])->getCategory()?->getId());
        self::assertSame(['Concert'], $this->themeNames($this->both));
        self::assertSame(['Concert'], $this->themeNames($this->twice), 'Once, not twice');
    }

    /**
     * The pages of the merged tag lead to the kept one, and so do those of a tag merged before into the merged one.
     */
    public function testThePagesOfAMergedTagLeadToTheKeptOne(): void
    {
        $formerId = $this->concerts->getId();
        MergedTagFactory::createOne(['formerId' => 999_001, 'formerSlug' => 'concerts-live', 'tag' => $this->concerts]);

        $this->merger()->apply($this->merger()->plan());

        $mergedTags = self::getContainer()->get(MergedTagRepository::class);
        self::assertSame($this->concert->getId(), $mergedTags->findTagByFormerId((int) $formerId)?->getId());
        self::assertSame($this->concert->getId(), $mergedTags->findTagByFormerSlug('concerts')?->getId());
        self::assertSame($this->concert->getId(), $mergedTags->findTagByFormerId(999_001)?->getId());
    }

    public function testTheKeptTagIsNamedAsTheImportsNowNameIt(): void
    {
        $hipHop = TagFactory::createOne(['name' => 'hip hop']);
        EventFactory::createMany(2, ['category' => $hipHop, 'themes' => []]);
        TagFactory::createOne(['name' => 'Hip hop....']);

        $plan = $this->merger()->plan();
        $this->merger()->apply($plan);

        $kept = TagFactory::find(['id' => $hipHop->getId()]);
        self::assertSame('Hip hop', $kept->getName());
        self::assertSame('hip-hop', $kept->getSlug());
        self::assertSame('hip hop', $kept->getMatchKey());
        self::assertSame('concert', TagFactory::find(['id' => $this->concert->getId()])->getMatchKey());
        self::assertSame(1, TagFactory::count(['matchKey' => 'hip hop']));
    }

    /**
     * The counts of events to come of the merged tag go, the kept tag's are recounted at the next count.
     */
    public function testTheCountsOfTheMergedTagGo(): void
    {
        UpcomingCategoryFactory::createOne(['tag' => $this->concerts]);

        $this->merger()->apply($this->merger()->plan());

        self::assertSame(0, UpcomingCategoryFactory::count());
    }

    /**
     * "66" (a department, on 48 events in production), "-": the events lose them, as category or theme, and they go.
     */
    public function testTheTagsWithoutALetterAreRemovedFromTheirEvents(): void
    {
        $department = TagFactory::createOne(['name' => '66']);
        $dash = TagFactory::createOne(['name' => '-']);
        $asCategory = EventFactory::createOne(['category' => $department, 'themes' => [$this->concert]]);
        $asTheme = EventFactory::createOne(['category' => $this->concert, 'themes' => [$dash, $department]]);
        UpcomingCategoryFactory::createOne(['tag' => $department]);

        $plan = $this->merger()->plan();
        self::assertSame(['66', '-'], array_column($plan->removals, 'name'));
        $this->merger()->apply($plan);

        self::assertSame(0, TagFactory::count(['name' => ['66', '-']]));
        self::assertNull(EventFactory::find(['id' => $asCategory->getId()])->getCategory());
        self::assertSame(['Concert'], $this->themeNames($asCategory));
        self::assertSame([], $this->themeNames($asTheme));
        self::assertSame(0, UpcomingCategoryFactory::count());
    }

    public function testThePlanWritesNothing(): void
    {
        $plan = $this->merger()->plan();

        self::assertCount(1, $plan->merges);
        self::assertSame('Concert', $plan->merges[0]->kept['name']);
        self::assertSame(['Concerts'], array_column($plan->merges[0]->merged, 'name'));
        self::assertSame(2, TagFactory::count(['name' => ['Concert', 'Concerts']]));
    }

    /**
     * Written by SQL: the search index hears of the events that changed tag and of the tags gone or renamed.
     */
    public function testTheSearchIndexFollows(): void
    {
        $lowercase = TagFactory::createOne(['name' => 'jazz']);
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();

        $this->merger()->apply($this->merger()->plan());

        $messages = array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent());
        $refreshed = array_merge(...array_map(static fn (RefreshEventDocuments $m): array => $m->eventIds, array_values(array_filter($messages, static fn (object $m): bool => $m instanceof RefreshEventDocuments))));
        self::assertEqualsCanonicalizing([$this->both->getId(), $this->twice->getId()], $refreshed);

        $deleted = array_values(array_filter($messages, static fn (object $m): bool => $m instanceof DeleteManyDocumentsByIdentifiers));
        self::assertSame([(string) $this->concerts->getId()], $deleted[0]->getDocumentIds());

        $replaced = array_values(array_filter($messages, static fn (object $m): bool => $m instanceof ReplaceManyDocuments));
        self::assertSame([$lowercase->getId()], $replaced[0]->getEntityIds());
    }

    private function merger(): TagMerger
    {
        return self::getContainer()->get(TagMerger::class);
    }

    /**
     * @return list<string>
     */
    private function themeNames(Event $event): array
    {
        return array_values(array_map(static fn (Tag $tag): string => (string) $tag->getName(), EventFactory::find(['id' => $event->getId()])->getThemes()->toArray()));
    }
}
