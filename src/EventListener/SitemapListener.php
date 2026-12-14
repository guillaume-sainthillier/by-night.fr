<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\EventListener;

use App\Controller\Location\AgendaController;
use App\Enum\Category;
use App\Enum\DateRangePreset;
use App\Repository\CityRepository;
use App\Repository\EventRepository;
use App\Repository\PageRepository;
use App\Repository\PlaceRepository;
use App\Repository\PublisherRepository;
use App\Repository\UserRepository;
use App\SEO\DatePageIndexingPolicy;
use App\SEO\EventIndexingPolicy;
use App\SEO\TagPageIndexingPolicy;
use DateTimeImmutable;
use DateTimeInterface;
use Presta\SitemapBundle\Event\SitemapPopulateEvent;
use Presta\SitemapBundle\Service\UrlContainerInterface;
use Presta\SitemapBundle\Sitemap\Url\UrlConcrete;
use Silarhi\TimeBundle\Calendar\AppCalendar;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Builds the sitemap from what deserves the crawl budget right now: listings and places with
 * upcoming events, and the events ending on or after the EventIndexingPolicy sitemap date.
 * Google ignores <priority> and <changefreq>, so being listed here is the actual signal; not
 * being listed does not remove a page from the index.
 */
final class SitemapListener
{
    /**
     * A city needs a full agenda page of upcoming events before its category pages are
     * submitted, and each of them as many events as a tag page (TagPageIndexingPolicy): a
     * thinner one is noindex.
     */
    public const int CATEGORY_PAGES_MIN_EVENTS = AgendaController::EVENT_PER_PAGE;

    /**
     * Rows read per query: the sections are read page by page on a cursor, so that MySQL's
     * buffered results never hold a whole section (toIterable() buffers it all the same).
     */
    private const int BATCH_SIZE = 1000;

    private UrlContainerInterface $urlContainer;

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly AppCalendar $calendar,
        private readonly EventIndexingPolicy $eventIndexingPolicy,
        private readonly DatePageIndexingPolicy $datePageIndexingPolicy,
        private readonly TagPageIndexingPolicy $tagPageIndexingPolicy,
        private readonly CityRepository $cityRepository,
        private readonly PlaceRepository $placeRepository,
        private readonly EventRepository $eventRepository,
        private readonly UserRepository $userRepository,
        private readonly PublisherRepository $publisherRepository,
        private readonly PageRepository $pageRepository,
    ) {
    }

    #[AsEventListener(event: SitemapPopulateEvent::class)]
    public function registerRoutes(SitemapPopulateEvent $event): void
    {
        $this->urlContainer = $event->getUrlContainer();
        $section = $event->getSection();

        $sections = [
            'app' => $this->registerStaticRoutes(...),
            'agenda' => $this->registerAgendaRoutes(...),
            'places' => $this->registerPlacesRoutes(...),
            'users' => $this->registerUserRoutes(...),
            'publishers' => $this->registerPublisherRoutes(...),
            'events' => $this->registerEventRoutes(...),
            'tags' => $this->registerTagRoutes(...),
            'pages' => $this->registerPageRoutes(...),
        ];

        foreach ($sections as $name => $generateFunction) {
            if (!$section || $name === $section) {
                \call_user_func($generateFunction, $name);
            }
        }
    }

    private function registerTagRoutes(?string $section): void
    {
        $tags = $this->cityRepository->findAllTagsSitemap(self::BATCH_SIZE);

        $seen = [];
        foreach ($tags as $tag) {
            $key = $tag['citySlug'] . '-' . $tag['tagId'];
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $this->addUrl(
                $section,
                'app_agenda_by_tag',
                [
                    'location' => $tag['citySlug'],
                    'tagSlug' => $tag['tagSlug'],
                    'tagId' => $tag['tagId'],
                ],
                null,
                UrlConcrete::CHANGEFREQ_DAILY,
                0.8
            );
        }
    }

    private function registerAgendaRoutes(?string $section): void
    {
        $cities = $this->cityRepository->findAllSitemap($this->today(), self::BATCH_SIZE);

        foreach ($cities as $city) {
            $this->addUrl($section, 'app_location_index', ['location' => $city['slug']], null, UrlConcrete::CHANGEFREQ_DAILY, 0.8);

            // The date pages of a busy city only: the others are not indexed
            if ($this->datePageIndexingPolicy->isBusy((int) $city['upcoming'])) {
                foreach (DateRangePreset::cases() as $preset) {
                    if (null !== $preset->getPageSlug()) {
                        $this->addUrl($section, 'app_agenda_by_date', ['dateSlug' => $preset->getPageSlug(), 'location' => $city['slug']], null, UrlConcrete::CHANGEFREQ_DAILY, 0.8);
                    }
                }
            }

            if ((int) $city['nb'] < self::CATEGORY_PAGES_MIN_EVENTS) {
                continue;
            }

            foreach (Category::cases() as $category) {
                if (!$this->tagPageIndexingPolicy->isIndexable((int) $city['category_' . $category->value])) {
                    continue;
                }

                $this->addUrl($section, 'app_agenda_by_type', ['typeSlug' => $category->getSlug(), 'location' => $city['slug']], null, UrlConcrete::CHANGEFREQ_DAILY, 0.8);
            }
        }
    }

    private function registerPlacesRoutes(?string $section): void
    {
        $places = $this->placeRepository->findAllSitemap($this->today(), self::BATCH_SIZE);

        foreach ($places as $place) {
            $this->addUrl(
                $section,
                'app_agenda_by_place',
                [
                    'placeSlug' => $place['slug'],
                    'location' => $place['city_slug'],
                ],
                null,
                UrlConcrete::CHANGEFREQ_DAILY,
                0.6
            );
        }
    }

    private function registerEventRoutes(?string $section): void
    {
        $today = $this->today();
        $events = $this->eventRepository->findAllSiteMap($this->eventIndexingPolicy->getSitemapSince(), self::BATCH_SIZE);

        foreach ($events as $event) {
            $isEventPast = $event['endDate'] < $today;
            $this->addUrl(
                $section,
                'app_event_details',
                [
                    'id' => $event['id'],
                    'slug' => $event['slug'],
                    'location' => $event['city_slug'] ?? $event['country_slug'],
                ],
                $event['updatedAt'],
                $isEventPast ? UrlConcrete::CHANGEFREQ_WEEKLY : UrlConcrete::CHANGEFREQ_DAILY,
                $isEventPast ? 0.3 : 1.0
            );
        }
    }

    private function registerUserRoutes(?string $section): void
    {
        $users = $this->userRepository->findAllSitemap($this->today(), self::BATCH_SIZE);

        foreach ($users as $user) {
            $this->addUrl(
                $section,
                'app_user_index',
                [
                    'id' => $user['id'],
                    'slug' => $user['slug'],
                ],
                $user['updatedAt'],
                UrlConcrete::CHANGEFREQ_DAILY,
                0.4
            );
        }
    }

    private function registerPublisherRoutes(?string $section): void
    {
        foreach ($this->publisherRepository->findAllSitemap($this->today(), self::BATCH_SIZE) as $publisher) {
            $this->addUrl(
                $section,
                'app_publisher_index',
                ['slug' => $publisher['slug']],
                $publisher['updatedAt'],
                UrlConcrete::CHANGEFREQ_DAILY,
                0.5
            );
        }
    }

    private function registerPageRoutes(?string $section): void
    {
        $pages = $this->pageRepository->findAllSitemap(self::BATCH_SIZE);

        foreach ($pages as $page) {
            $this->addUrl(
                $section,
                'app_page_show',
                ['slug' => $page['slug']],
                $page['updatedAt'],
                UrlConcrete::CHANGEFREQ_MONTHLY,
                0.5
            );
        }
    }

    private function registerStaticRoutes(?string $section): void
    {
        $staticRoutes = [
            'app_search_index',
            'app_index',
            'app_about',
            'app_plus',
            'app_main_cookie',
            'app_legal_mentions',
            'app_privacy_policy',
            'app_terms',
            'app_transparency',
            'app_advertisers',
            'app_assistants',
        ];

        foreach ($staticRoutes as $route) {
            $this->addUrl($section, $route);
        }
    }

    private function today(): DateTimeImmutable
    {
        return $this->calendar->today();
    }

    private function addUrl(string $section, string $name, array $params = [], ?DateTimeInterface $lastMod = null, ?string $changefreq = null, float $priority = 0.6): void
    {
        $url = $this->urlGenerator->generate($name, $params, UrlGeneratorInterface::ABSOLUTE_URL);

        $url = new UrlConcrete(
            $url,
            $lastMod,
            $changefreq ?: UrlConcrete::CHANGEFREQ_DAILY,
            $priority
        );

        $this->urlContainer->addUrl($url, $section);
    }
}
