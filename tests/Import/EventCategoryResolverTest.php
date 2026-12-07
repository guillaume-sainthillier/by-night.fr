<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Import;

use App\Entity\Event;
use App\Enum\Category;
use App\Factory\EventFactory;
use App\Factory\TagFactory;
use App\Import\EventCategorizer;
use App\Import\EventCategoryResolver;
use App\Repository\EventRepository;
use App\Tests\AppKernelTestCase;
use DateTimeImmutable;

use function Zenstruck\Foundry\Persistence\refresh;
use function Zenstruck\Foundry\Persistence\save;

/**
 * An event is what its source's category is mapped to, else what most of its themes are, the first in the enum's order
 * between equals, else what its words name. The imports apply it event by event, the nightly pass by block: both say
 * the same.
 */
final class EventCategoryResolverTest extends AppKernelTestCase
{
    public function testTheSourceCategoryDecidesWhenItIsMapped(): void
    {
        $event = $this->event(source: Category::Concert, themes: [Category::Theatre, Category::Theatre]);

        self::assertSame(Category::Concert, $this->resolver()->resolve($event->getSourceCategory(), $event->getThemes()));
    }

    public function testElseMostThemesDecide(): void
    {
        $event = $this->event(source: null, themes: [Category::Dance, Category::Theatre, Category::Theatre, null]);

        self::assertSame(Category::Theatre, $this->resolver()->resolve($event->getSourceCategory(), $event->getThemes()));
    }

    public function testBetweenEqualsTheFirstOfTheEnumDecides(): void
    {
        // Théâtre comes before Danse in the enum, whatever the themes' order
        $event = $this->event(source: null, themes: [Category::Dance, Category::Theatre]);

        self::assertSame(Category::Theatre, $this->resolver()->resolve($event->getSourceCategory(), $event->getThemes()));
    }

    public function testUnmappedTagsSayNothing(): void
    {
        $event = $this->event(source: null, themes: [null, null], unmappedSource: true);

        self::assertNull($this->resolver()->resolve($event->getSourceCategory(), $event->getThemes()));
    }

    /**
     * A member's choice stands; an imported event follows its tags.
     */
    public function testAMembersChoiceStands(): void
    {
        $byMember = $this->event(source: Category::Concert, themes: []);
        $byMember->setFromData(null);
        $imported = $this->event(source: Category::Concert, themes: []);

        self::assertSame(Category::Theatre, $this->resolver()->categoryOf($byMember, Category::Theatre));
        self::assertSame(Category::Concert, $this->resolver()->categoryOf($byMember, null));
        self::assertSame(Category::Concert, $this->resolver()->categoryOf($imported, Category::Theatre));
    }

    /**
     * No tag mapped: the words of its name, its type or its tags.
     */
    public function testElseItsWordsDecide(): void
    {
        $event = $this->event(source: null, themes: [null], unmappedSource: true);
        $event->setName('Grande brocante de printemps');

        self::assertNull($this->resolver()->resolve($event->getSourceCategory(), $event->getThemes()));
        self::assertSame(Category::Market, $this->resolver()->categoryOf($event, null));
    }

    /**
     * The nightly pass (EventCategorizer) says what the imports say, and follows a mapping changed since.
     */
    public function testTheNightlyPassAgreesWithTheResolver(): void
    {
        $events = [
            $this->event(source: Category::Concert, themes: [Category::Theatre]),
            $this->event(source: null, themes: [Category::Dance, Category::Theatre, Category::Theatre]),
            $this->event(source: null, themes: [Category::Dance, Category::Theatre]),
            $this->event(source: null, themes: [null], unmappedSource: true),
            $this->event(source: null, themes: [null], unmappedSource: true, name: 'Grande brocante de printemps'),
            $this->event(source: Category::Concert, themes: [], name: 'Grande brocante de printemps'),
        ];
        // Mapped since its import: the nightly pass catches up
        $tag = $events[3]->getSourceCategory();
        self::assertNotNull($tag);
        save($tag->setCategory(Category::Market));

        $this->categorize();

        foreach ($events as $event) {
            $expected = $this->resolver()->categoryOf($event, null);
            self::assertSame($expected, refresh($event)->getCategory(), (string) $event->getName());
        }
        self::assertSame(Category::Market, $events[3]->getCategory());
        self::assertSame([Category::Market, Category::Concert], [$events[4]->getCategory(), $events[5]->getCategory()], 'Its words, unless a tag is mapped');
    }

    /**
     * A member's category stands; one left without gets its tags'.
     */
    public function testTheNightlyPassKeepsAMembersCategory(): void
    {
        $chosen = $this->event(source: Category::Concert, themes: []);
        $chosen->setFromData(null);
        $chosen->setCategory(Category::Theatre);
        $without = $this->event(source: Category::Concert, themes: []);
        $without->setFromData(null);
        $without->setCategory(null);
        save($chosen);
        save($without);

        $this->categorize();

        self::assertSame(Category::Theatre, refresh($chosen)->getCategory());
        self::assertSame(Category::Concert, refresh($without)->getCategory());
    }

    public function testTheNightlyPassLeavesTheEventsOverByDefault(): void
    {
        $over = $this->event(source: Category::Concert, themes: [], endDate: new DateTimeImmutable('-10 days'));

        $this->categorize();
        self::assertNull(refresh($over)->getCategory());

        $this->categorize(upcomingOnly: false);
        self::assertSame(Category::Concert, refresh($over)->getCategory());
    }

    /**
     * @param list<Category|null> $themes a tag per theme, mapped to that category (or to none)
     */
    private function event(?Category $source, array $themes, bool $unmappedSource = false, ?DateTimeImmutable $endDate = null, string $name = 'Lorem ipsum dolor'): Event
    {
        $endDate ??= new DateTimeImmutable('tomorrow');
        $event = EventFactory::new()->withDates($endDate)->create([
            'name' => $name,
            'type' => null,
            'sourceCategory' => null !== $source || $unmappedSource ? TagFactory::createOne(['category' => $source]) : null,
            'themes' => array_map(static fn (?Category $category) => TagFactory::createOne(['category' => $category]), $themes),
            'fromData' => 'openagenda',
        ]);
        // Written as the imports wrote it before the categories came
        save($event->setCategory(null));

        return $event;
    }

    private function categorize(bool $upcomingOnly = true): void
    {
        self::getContainer()->get(EventCategorizer::class)->categorize(0, self::getContainer()->get(EventRepository::class)->findMaxId(), $upcomingOnly);
    }

    private function resolver(): EventCategoryResolver
    {
        return self::getContainer()->get(EventCategoryResolver::class);
    }
}
