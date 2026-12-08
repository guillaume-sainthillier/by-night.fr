<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Controller\Location;

use App\App\AppContext;
use App\App\Location;
use App\Controller\AbstractController as BaseController;
use App\Entity\Event;
use App\Entity\PartnerOffer;
use App\Entity\Place;
use App\Entity\Tag;
use App\Enum\Category;
use App\Enum\DateRangePreset;
use App\Form\Type\SearchType;
use App\Manager\PlaceRedirectManager;
use App\Manager\TagRedirectManager;
use App\Partner\PartnerOfferProvider;
use App\Repository\EventRepository;
use App\Routing\AgendaUrlGenerator;
use App\Routing\CategorySlugRequirement;
use App\Routing\DatePageSlugRequirement;
use App\Search\AgendaFacets;
use App\Search\AgendaSection;
use App\Search\SearchEvent;
use App\SearchRepository\AgendaFacetsLoader;
use App\SearchRepository\EventElasticaRepository;
use App\SearchRepository\ResultWindow;
use App\SEO\DatePageIndexingPolicy;
use App\SEO\TagPageIndexingPolicy;
use App\Stats\LocationPortalProvider;
use FOS\ElasticaBundle\Manager\RepositoryManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class AgendaController extends BaseController
{
    public const int EVENT_PER_PAGE = 15;

    /**
     * The pages of an agenda worth indexing: in 30 days of December 2026, the search engines brought 54 visits to its
     * pages past the 50th, and bingbot asked for them by the thousand an hour
     */
    private const int INDEXED_PAGES = 5;

    /** The busiest venues of the filters */
    private const int PLACES = 6;

    /** The tags no category takes with the most events to come in the location, its "Thèmes du moment" */
    private const int CATEGORIES = 6;

    /** The busiest tags of the filters under each category */
    private const int TYPE_CATEGORIES = 4;

    // Shared by the CDN for visitors only (SharedCacheListener); never by a browser, which would keep it after a login
    #[Cache(maxage: 0, smaxage: 600, public: true, staleWhileRevalidate: 600, staleIfError: 86400)]
    #[Route(path: '/{page<%patterns.page%>}', name: 'app_location_index', options: ['expose' => true], methods: ['GET'])]
    #[Route(path: '/{dateSlug}/{page<%patterns.page%>}', name: 'app_agenda_by_date', requirements: ['dateSlug' => new DatePageSlugRequirement()], methods: ['GET'])]
    #[Route(path: '/agenda/sortir/{typeSlug}/{page<%patterns.page%>}', name: 'app_agenda_by_type', requirements: ['typeSlug' => new CategorySlugRequirement()], methods: ['GET'])]
    #[Route(path: '/agenda/sortir-a/{placeSlug<%patterns.slug%>}/{page<%patterns.page%>}', name: 'app_agenda_by_place', methods: ['GET'])]
    #[Route(path: '/agenda/tag/{tagSlug<%patterns.slug%>}--{tagId<%patterns.id%>}/{page<%patterns.page%>}', name: 'app_agenda_by_tag', requirements: ['tagId' => '\d+'], methods: ['GET'])]
    #[Route(path: '/agenda/tag/{legacyTag}/{page<%patterns.page%>}', name: 'app_agenda_by_tags', methods: ['GET'])]
    public function index(
        AppContext $appContext,
        Request $request,
        RepositoryManagerInterface $repositoryManager,
        EventRepository $eventRepository,
        PlaceRedirectManager $placeRedirectManager,
        TagRedirectManager $tagRedirectManager,
        AgendaUrlGenerator $agendaUrlGenerator,
        AgendaFacetsLoader $agendaFacetsLoader,
        LocationPortalProvider $locationPortalProvider,
        DatePageIndexingPolicy $datePageIndexingPolicy,
        TagPageIndexingPolicy $tagPageIndexingPolicy,
        PartnerOfferProvider $partnerOfferProvider,
        int $page = 1,
        ?string $typeSlug = null,
        ?string $placeSlug = null,
        ?string $tagSlug = null,
        ?int $tagId = null,
        ?string $legacyTag = null,
        ?string $dateSlug = null,
    ): Response {
        $location = $appContext->getLocation();
        $currentRoute = $request->attributes->getString('_route');
        // The page of the location itself: "/toulouse", "/toulouse/2"
        $isLocationPage = 'app_location_index' === $currentRoute;
        // The page of a date shortcut of the location: "/toulouse/ce-week-end"
        $datePage = null !== $dateSlug ? DateRangePreset::fromPageSlug($dateSlug) : null;

        $type = null !== $typeSlug ? Category::tryFrom($typeSlug) : null;
        $place = null;
        $tag = null;

        // The venue of the URL, else a redirect to its own URL or to the location's page
        if ('app_agenda_by_place' === $currentRoute) {
            $place = $placeRedirectManager->getPlace($placeSlug, $location);
        }

        // Handle tag filtering (canonical route with ID)
        if (null !== $tagId) {
            $tag = $tagRedirectManager->getTag($tagId, $tagSlug, $location->getSlug(), 'app_agenda_by_tag', ['page' => $page]);
        }

        // Handle legacy tag route (slug only, no ID) - redirects to canonical URL
        if (null !== $legacyTag) {
            $tag = $tagRedirectManager->getTag(null, $legacyTag, $location->getSlug(), 'app_agenda_by_tag', ['page' => $page]);
        }

        // A tag mapped to a category is the category: its page leads to the category's, its other filters kept
        if (null !== $tag && null !== $tag->getCategory()) {
            return $this->redirect($agendaUrlGenerator->generate($location->getSlug(), $tag->getCategory(), filters: array_diff_key($request->query->all(), [AgendaUrlGenerator::TYPE => true])), Response::HTTP_MOVED_PERMANENTLY);
        }

        // A venue or a tag page narrowed down by the query string: "?type=etudiant&tag=40"
        [$type, $tag] = $agendaUrlGenerator->resolveQuery($request, $type, $place, $tag);

        // Search for events
        $search = $this->createSearch($location, $type, $place, $tag);
        $search->setWhen($datePage);
        [$formAction, $formQuery] = $agendaUrlGenerator->formTarget($location->getSlug(), $type, $place, $tag, $datePage);

        // Create and submit the form
        $form = $this->createForm(SearchType::class, $search, [
            'action' => $formAction,
            'method' => 'get',
        ]);
        $form->submit($request->query->all(), false);

        // The parameters of the page's route but its page number, the type and the category of a venue included
        [$route, $routeParams] = $agendaUrlGenerator->route($location->getSlug(), $type, $place, $tag, $search->getPreset());
        $filters = $this->buildFilters($request, $search);

        // The location's agenda and its date pages are one page told apart by its date shortcut: each period has a
        // single URL, "/toulouse?when=this_weekend" being "/toulouse/ce-week-end", and the date page with other dates
        // the location's agenda with them
        if ($route !== $currentRoute) {
            return $this->redirect($agendaUrlGenerator->generate($location->getSlug(), $type, $place, $tag, [...$filters, 'page' => $page > 1 ? $page : null]), Response::HTTP_MOVED_PERMANENTLY);
        }

        // Execute search
        /** @var EventElasticaRepository $repository */
        $repository = $repositoryManager->getRepository(Event::class);
        $isValid = !$form->isSubmitted() || $form->isValid();
        if ($isValid) {
            $eventsAdapter = $repository->findWithSearch($search);
            $events = $this->createMultipleEagerLoadingPaginatorFromAdapter(
                $eventsAdapter,
                $eventRepository,
                $page,
                self::EVENT_PER_PAGE,
                ['view' => 'events:agenda:list'],
            );
            // Pages past the result window are past the last page
            $events->setMaxNbPages(ResultWindow::getMaxPages(self::EVENT_PER_PAGE));
        } else {
            $events = $this->createEmptyPaginator($page, self::EVENT_PER_PAGE);
        }

        // A page past the last one is gone: the events it listed are over. A redirect to the last page kept the
        // crawlers asking for it again, page 140 of a small town's agenda at every visit (bingbot, December 2026)
        if ($isValid && $page > $events->getNbPages()) {
            throw new GoneHttpException(\sprintf('Page %d of the agenda "%s" is past its last page (%d).', $page, $request->getPathInfo(), $events->getNbPages()));
        }

        // Invalid filters list nothing: their first page
        if ($page > $events->getNbPages()) {
            return $this->redirect($agendaUrlGenerator->generate($location->getSlug(), $type, $place, $tag, $filters));
        }

        $dateRange = $search->getDateRange();
        $sections = AgendaSection::fromEvents($events->getCurrentPageResults(), $dateRange->from, $dateRange->to);

        $facets = $isValid ? $agendaFacetsLoader->load($search, $sections, self::PLACES, self::TYPE_CATEGORIES) : new AgendaFacets();

        return $this->render('location/agenda/index.html.twig', [
            'location' => $location,
            'placeName' => $place?->getName(),
            'placeSlug' => $place?->getSlug(),
            'place' => $place,
            'tag' => $tag?->getName(),
            'tagEntity' => $tag,
            'type' => $type,
            'datePage' => $datePage,
            'datePagesIndexable' => $datePageIndexingPolicy->isIndexable($location),
            // A tag or a category page listing a handful of events is thin content repeated by the thousand
            'tagPageIndexable' => (null === $tag && null === $type) || $tagPageIndexingPolicy->isIndexable($events->getNbResults()),
            'events' => $events,
            'sections' => $sections,
            'facets' => $facets,
            'categories' => $eventRepository->findUpcomingCategories($location, self::CATEGORIES),
            'page' => $page,
            'pageIndexable' => $page <= self::INDEXED_PAGES,
            'search' => $search,
            'dateRange' => $dateRange,
            'isValid' => $isValid,
            'routeParams' => $routeParams,
            'formQuery' => $formQuery,
            'filters' => $filters,
            'undatedFilters' => array_diff_key($filters, ['when' => true, 'dateRange' => true]),
            'unpricedFilters' => array_diff_key($filters, ['price' => true]),
            'form' => $form,
            // The first page of the location also introduces it: its busiest cities, and its neighbours
            'portal' => $isLocationPage && 1 === $page ? $locationPortalProvider->getPortal($location) : null,
            'partnerOffers' => $this->getPartnerOffers($partnerOfferProvider, $location, $place, $isLocationPage && 1 === $page),
        ]);
    }

    /**
     * The location's agenda used to be a page of its own, besides the page of the location: they are one page now.
     */
    #[Route(path: '/agenda/{page<%patterns.page%>}', name: 'app_agenda_legacy', methods: ['GET'])]
    public function legacyIndex(Request $request, string $location, int $page = 1): Response
    {
        return $this->redirectToRoute('app_location_index', [
            ...$request->query->all(),
            'location' => $location,
            'page' => $page > 1 ? $page : null,
        ], Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * The filters of the query string, which the links of the page keep: the period, the price, the keywords, the radius. The type
     * and the category are left out, as the route parameters already hold them (AgendaUrlGenerator::route()). The period is the search's: its
     * shortcut by name, which stays true the next week, else the dates picked. An unknown price shortcut is left out.
     *
     * @return array<string, mixed>
     */
    /**
     * What else to do there, from the affiliate partners that sell no dated event: on a venue's agenda, and in the
     * introduction of a city (the first page of its agenda); a country page shows none.
     *
     * @return list<PartnerOffer>
     */
    private function getPartnerOffers(PartnerOfferProvider $partnerOfferProvider, Location $location, ?Place $place, bool $isIntroduced): array
    {
        if (null !== $place) {
            return $partnerOfferProvider->getForPlace($place);
        }

        $city = $location->getCity();

        return $isIntroduced && null !== $city ? $partnerOfferProvider->getForCity($city) : [];
    }

    private function buildFilters(Request $request, SearchEvent $search): array
    {
        $filters = $request->query->all();
        unset($filters['page'], $filters[AgendaUrlGenerator::TYPE], $filters[AgendaUrlGenerator::CATEGORY], $filters['when'], $filters['dateRange'], $filters['price']);
        if (null === $search->getTerm()) {
            unset($filters['term']);
        }

        $preset = $search->getPreset();
        if (null === $preset) {
            $filters['dateRange'] = $search->getDateRange()->toQuery();
        } elseif (DateRangePreset::Anytime !== $preset) {
            $filters['when'] = $preset->value;
        }

        if (null !== $search->getPrice()) {
            $filters['price'] = $search->getPrice()->value;
        }

        return $filters;
    }

    private function createSearch(Location $location, ?Category $type, ?Place $place, ?Tag $tag): SearchEvent
    {
        $search = new SearchEvent();
        if (null !== $place) {
            $search->setLieux([$place->getId()]);
        }

        if (null !== $tag) {
            $search->setTagId($tag->getId());
        }

        $search->setLocation($location);
        $search->setCategory($type);

        return $search;
    }
}
