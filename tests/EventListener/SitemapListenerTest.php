<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\EventListener;

use App\Entity\City;
use App\Entity\Event;
use App\Entity\Place;
use App\Enum\Category;
use App\EventListener\SitemapListener;
use App\Factory\CityFactory;
use App\Factory\EventFactory;
use App\Factory\PlaceFactory;
use App\Factory\PublisherFactory;
use App\Factory\TagFactory;
use App\Factory\UserEventFactory;
use App\Factory\UserFactory;
use App\SEO\DatePageIndexingPolicy;
use App\SEO\TagPageIndexingPolicy;
use App\Tests\AppKernelTestCase;
use App\Tests\Stats\CountsUpcomingEvents;
use DateTimeImmutable;
use LogicException;
use Presta\SitemapBundle\Event\SitemapPopulateEvent;
use Presta\SitemapBundle\Service\UrlContainerInterface;
use Presta\SitemapBundle\Sitemap\Url\Url;
use Presta\SitemapBundle\Sitemap\Url\UrlConcrete;

/**
 * The sitemap only lists what is worth indexing now: Google ignores priorities, so a past
 * event or an empty listing must be left out rather than demoted.
 */
final class SitemapListenerTest extends AppKernelTestCase
{
    use CountsUpcomingEvents;

    public function testAppSectionListsTheContentPages(): void
    {
        $urls = $this->collectSection('app');

        foreach (['/a-propos', '/en-savoir-plus', '/transparence', '/annonceurs'] as $path) {
            self::assertContains($path, $urls);
        }
    }

    public function testEventsSectionOnlyListsEventsStillWorthIndexing(): void
    {
        $place = $this->createPlace(CityFactory::toulouse()->create(), 'Le Bikini');
        $upcoming = $this->createEvent($place, 10);
        $recentlyEnded = $this->createEvent($place, -10);
        $longEnded = $this->createEvent($place, -60);
        $duplicate = EventFactory::createOne(['place' => $place, 'duplicateOf' => $upcoming] + $this->dates(10));
        $draft = EventFactory::createOne(['place' => $place, 'draft' => true] + $this->dates(10));

        $paths = $this->collectSection('events');

        self::assertContains($this->eventPath($upcoming), $paths);
        self::assertContains($this->eventPath($recentlyEnded), $paths, 'A just-ended event stays listed during the grace period');
        self::assertNotContains($this->eventPath($longEnded), $paths);
        self::assertNotContains($this->eventPath($duplicate), $paths);
        self::assertNotContains($this->eventPath($draft), $paths);
    }

    public function testPlacesSectionListsPathBasedUrlsOfPlacesWithUpcomingEvents(): void
    {
        $city = CityFactory::toulouse()->create();
        $this->createEvent($this->createPlace($city, 'Le Bikini'), 10);
        $this->createEvent($this->createPlace($city, 'Le Phare'), -60);

        self::assertSame(['/toulouse/agenda/sortir-a/le-bikini'], $this->collectSection('places'));
    }

    public function testAgendaSectionListsEachCityWithUpcomingEventsOnce(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $bordeaux = CityFactory::createOne(['name' => 'Bordeaux', 'country' => $toulouse->getCountry()]);
        $this->createEvent($this->createPlace($toulouse, 'Le Bikini'), 10);
        $this->createEvent($this->createPlace($bordeaux, 'Le Rocher'), -60);

        self::assertSame(['/toulouse'], $this->collectSection('agenda'));
    }

    public function testCategoryPagesNeedAFullPageOfUpcomingEvents(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $bordeaux = CityFactory::createOne(['name' => 'Bordeaux', 'country' => $toulouse->getCountry()]);
        EventFactory::createMany(SitemapListener::CATEGORY_PAGES_MIN_EVENTS, ['place' => $this->createPlace($toulouse, 'Le Bikini'), 'category' => Category::Concert] + $this->dates(10));
        EventFactory::createMany(SitemapListener::CATEGORY_PAGES_MIN_EVENTS - 1, ['place' => $this->createPlace($bordeaux, 'Le Rocher'), 'category' => Category::Concert] + $this->dates(10));

        $paths = $this->collectSection('agenda');

        self::assertContains('/toulouse/agenda/sortir/concert', $paths);
        self::assertNotContains('/bordeaux/agenda/sortir/concert', $paths);
    }

    /**
     * A category page is submitted with as many events to come as a tag page (TagPageIndexingPolicy), those of its
     * audience included for Famille and Étudiant; a thinner one is noindex.
     */
    public function testCategoryPagesNeedAsManyUpcomingEventsAsATagPage(): void
    {
        $place = $this->createPlace(CityFactory::toulouse()->create(), 'Le Bikini');
        EventFactory::createMany(SitemapListener::CATEGORY_PAGES_MIN_EVENTS, ['place' => $place, 'category' => null] + $this->dates(10));
        EventFactory::createMany(TagPageIndexingPolicy::MIN_EVENTS, ['place' => $place, 'category' => Category::Concert] + $this->dates(10));
        EventFactory::createMany(TagPageIndexingPolicy::MIN_EVENTS - 1, ['place' => $place, 'category' => Category::Theatre] + $this->dates(10));
        // Famille: its category, and its audience whatever their category
        EventFactory::createOne(['place' => $place, 'category' => Category::Family] + $this->dates(10));
        EventFactory::createMany(TagPageIndexingPolicy::MIN_EVENTS - 1, ['place' => $place, 'category' => Category::Circus, 'agendaTypes' => ['family']] + $this->dates(10));
        // Nothing for past student parties
        EventFactory::createMany(TagPageIndexingPolicy::MIN_EVENTS, ['place' => $place, 'category' => Category::Student] + $this->dates(-10));

        self::assertSame([
            '/toulouse',
            '/toulouse/agenda/sortir/concert',
            '/toulouse/agenda/sortir/famille',
        ], $this->collectSection('agenda'));
    }

    public function testDatePagesAreSubmittedForBusyCitiesOnly(): void
    {
        $toulouse = CityFactory::toulouse()->create();
        $bordeaux = CityFactory::createOne(['name' => 'Bordeaux', 'country' => $toulouse->getCountry()]);
        EventFactory::createMany(DatePageIndexingPolicy::MIN_UPCOMING_EVENTS, ['place' => $this->createPlace($toulouse, 'Le Bikini'), 'sourceCategory' => null, 'themes' => []] + $this->dates(10));
        EventFactory::createMany(DatePageIndexingPolicy::MIN_UPCOMING_EVENTS - 1, ['place' => $this->createPlace($bordeaux, 'Le Rocher'), 'sourceCategory' => null, 'themes' => []] + $this->dates(10));
        self::counter()->refresh();

        $paths = $this->collectSection('agenda');

        self::assertContains('/toulouse/ce-soir', $paths);
        self::assertContains('/toulouse/ce-week-end', $paths);
        self::assertContains('/bordeaux', $paths);
        self::assertNotContains('/bordeaux/ce-week-end', $paths);
    }

    public function testUsersSectionOnlyListsMembersWithUpcomingEventsInTheirCalendar(): void
    {
        $place = $this->createPlace(CityFactory::toulouse()->create(), 'Le Bikini');
        $active = UserFactory::createOne(['username' => 'active']);
        $retired = UserFactory::createOne(['username' => 'retired']);
        UserFactory::createOne(['username' => 'lurker']);
        UserEventFactory::createOne(['user' => $active, 'event' => $this->createEvent($place, 10)]);
        UserEventFactory::createOne(['user' => $retired, 'event' => $this->createEvent($place, -60)]);

        self::assertSame([\sprintf('/membres/active--%d', $active->getId())], $this->collectSection('users'));
    }

    public function testPublishersSectionOnlyListsPublishersWithUpcomingEventsOnline(): void
    {
        $place = $this->createPlace(CityFactory::toulouse()->create(), 'Le Bikini');
        $active = PublisherFactory::createOne(['name' => 'Le Bikini']);
        $retired = PublisherFactory::createOne(['name' => 'Le Ramier']);
        $drafting = PublisherFactory::createOne(['name' => 'Le Metronum']);
        EventFactory::createMany(2, ['publisher' => $active, 'place' => $place] + $this->dates(10));
        EventFactory::createOne(['publisher' => $retired, 'place' => $place] + $this->dates(-60));
        EventFactory::createOne(['publisher' => $drafting, 'place' => $place, 'draft' => true] + $this->dates(10));

        self::assertSame(['/organisateurs/le-bikini'], $this->collectSection('publishers'));
    }

    public function testTagsSectionOnlyListsTagsOfPublishedUpcomingEvents(): void
    {
        $place = $this->createPlace(CityFactory::toulouse()->create(), 'Le Bikini');
        $jazz = TagFactory::createOne(['name' => 'Jazz']);
        // Enough events each for a page worth indexing (TagPageIndexingPolicy): what leaves the others out is their state
        $published = EventFactory::createMany(4, ['place' => $place, 'sourceCategory' => $jazz, 'themes' => []] + $this->dates(10))[0];
        // Each left-out event carries its tag both ways: as its category and as a theme
        $draft = TagFactory::createOne(['name' => 'Brouillon']);
        EventFactory::createMany(4, ['place' => $place, 'sourceCategory' => $draft, 'themes' => [$draft], 'draft' => true] + $this->dates(10));
        $duplicate = TagFactory::createOne(['name' => 'Doublon']);
        EventFactory::createMany(4, ['place' => $place, 'sourceCategory' => $duplicate, 'themes' => [$duplicate], 'duplicateOf' => $published] + $this->dates(10));
        $past = TagFactory::createOne(['name' => 'Passé']);
        EventFactory::createMany(4, ['place' => $place, 'sourceCategory' => $past, 'themes' => [$past]] + $this->dates(-60));

        self::assertSame([\sprintf('/toulouse/agenda/tag/jazz--%d', $jazz->getId())], $this->collectSection('tags'));
    }

    /**
     * A tag mapped to a category leads to the category's page: its own page is not submitted, as category or as theme.
     */
    public function testTagsSectionLeavesOutTheTagsMappedToACategory(): void
    {
        $place = $this->createPlace(CityFactory::toulouse()->create(), 'Le Bikini');
        $jazz = TagFactory::createOne(['name' => 'Jazz']);
        $concerts = TagFactory::createOne(['name' => 'Concerts', 'category' => Category::Concert]);
        EventFactory::createMany(4, ['place' => $place, 'sourceCategory' => $concerts, 'themes' => [$jazz]] + $this->dates(10));
        EventFactory::createMany(4, ['place' => $place, 'sourceCategory' => $jazz, 'themes' => [$concerts]] + $this->dates(10));

        self::assertSame([\sprintf('/toulouse/agenda/tag/jazz--%d', $jazz->getId())], $this->collectSection('tags'));
    }

    private function createPlace(City $city, string $name): Place
    {
        return PlaceFactory::createOne(['name' => $name, 'city' => $city, 'country' => $city->getCountry()]);
    }

    private function createEvent(Place $place, int $daysFromToday): Event
    {
        return EventFactory::createOne(['place' => $place] + $this->dates($daysFromToday));
    }

    /**
     * @return array{startDate: DateTimeImmutable, endDate: DateTimeImmutable}
     */
    private function dates(int $daysFromToday): array
    {
        $date = new DateTimeImmutable('today')->modify(\sprintf('%+d days', $daysFromToday));

        return ['startDate' => $date, 'endDate' => $date];
    }

    private function eventPath(Event $event): string
    {
        return \sprintf('/%s/soiree/%s--%d', $event->getLocationSlug(), $event->getSlug(), $event->getId());
    }

    /**
     * @return list<string>
     */
    private function collectSection(string $section): array
    {
        $urlContainer = new class implements UrlContainerInterface {
            /** @var list<string> */
            public array $locs = [];

            public function addUrl(Url $url, string $section): void
            {
                if (!$url instanceof UrlConcrete) {
                    throw new LogicException('The sitemap only emits plain URLs');
                }

                $this->locs[] = $url->getLoc();
            }
        };

        self::getContainer()->get('event_dispatcher')->dispatch(
            new SitemapPopulateEvent($urlContainer, self::getContainer()->get('router'), $section)
        );

        return array_map(static function (string $loc): string {
            $query = parse_url($loc, \PHP_URL_QUERY);

            return parse_url($loc, \PHP_URL_PATH) . (\is_string($query) ? '?' . $query : '');
        }, $urlContainer->locs);
    }
}
