<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Api\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use App\Api\ApiResource\SearchResult;
use App\Api\Pagination\ArrayPaginator;
use App\App\LazyLocationFactory;
use App\Entity\City;
use App\Entity\Event;
use App\Entity\Place;
use App\Entity\Tag;
use App\Entity\User;
use App\Repository\EventRepository;
use App\Repository\PlaceRepository;
use App\SearchRepository\CityElasticaRepository;
use App\SearchRepository\EventElasticaRepository;
use App\SearchRepository\PlaceElasticaRepository;
use App\SearchRepository\ResultWindow;
use App\SearchRepository\TagElasticaRepository;
use App\SearchRepository\UserElasticaRepository;
use App\Utils\NextSessionLabel;
use FOS\ElasticaBundle\HybridResult;
use FOS\ElasticaBundle\Manager\RepositoryManagerInterface;
use MessageFormatter;
use Pagerfanta\PagerfantaInterface;
use RuntimeException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @implements ProviderInterface<SearchResult>
 */
final readonly class SearchProvider implements ProviderInterface
{
    public function __construct(
        private RepositoryManagerInterface $repositoryManager,
        private LazyLocationFactory $lazyLocationFactory,
        private UrlGeneratorInterface $urlGenerator,
        private Pagination $pagination,
        private EventRepository $eventRepository,
        private PlaceRepository $placeRepository,
    ) {
    }

    /**
     * @return iterable<SearchResult>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): iterable
    {
        $query = trim($context['filters']['q'] ?? '');
        if ('' === $query) {
            return [];
        }

        $limit = $this->pagination->getLimit($operation, $context);
        $page = $this->pagination->getPage($context);

        // The limit shared between the types: events, cities, venues, members and tags
        $itemsPerType = max(1, (int) ceil($limit / 5));
        if (!ResultWindow::contains($page, $itemsPerType)) {
            return [];
        }

        // A slug the page sends back, which may name a city renamed or merged since: no city then
        $citySlug = $context['filters']['city'] ?? null;
        $near = \is_string($citySlug) && '' !== $citySlug ? $this->lazyLocationFactory->createWithCity($citySlug)?->getCity() : null;

        // Get paginated hybrid results from each repository
        $eventsPaginator = $this->getEventsPaginator($query, $near, $page, $itemsPerType);
        $citiesPaginator = $this->getCitiesPaginator($query, $page, $itemsPerType);
        $placesPaginator = $this->getPlacesPaginator($query, $near, $page, $itemsPerType);
        $usersPaginator = $this->getUsersPaginator($query, $page, $itemsPerType);
        $tagsPaginator = $this->getTagsPaginator($query, $page, $itemsPerType);

        // Transform and combine results
        $results = [
            ...$this->transformEventResults($eventsPaginator),
            ...$this->transformCityResults($citiesPaginator),
            ...$this->transformPlaceResults($placesPaginator),
            ...$this->transformUserResults($usersPaginator),
            ...$this->transformTagResults($tagsPaginator),
        ];

        $paginators = [$eventsPaginator, $citiesPaginator, $placesPaginator, $usersPaginator, $tagsPaginator];

        /* @var ArrayPaginator<SearchResult> */
        return new ArrayPaginator(
            items: $results,
            totalItems: array_sum(array_map(static fn (PagerfantaInterface $paginator): int => $paginator->getNbResults(), $paginators)),
            currentPage: $page,
            itemsPerPage: $limit,
            // A page lists $itemsPerType hits of each type: the pages last as long as the type
            // with the most hits, within the window Elasticsearch serves
            lastPage: min(
                max(array_map(static fn (PagerfantaInterface $paginator): int => $paginator->getNbPages(), $paginators)),
                ResultWindow::getMaxPages($itemsPerType),
            ),
        );
    }

    /**
     * @return PagerfantaInterface<HybridResult<Event>>
     */
    private function getEventsPaginator(string $query, ?City $near, int $page, int $itemsPerType): PagerfantaInterface
    {
        /** @var EventElasticaRepository $repo */
        $repo = $this->repositoryManager->getRepository(Event::class);

        return $this->atPage($repo->findWithHighlightsPaginated($query, $near), $page, $itemsPerType);
    }

    /**
     * @return PagerfantaInterface<HybridResult<City>>
     */
    private function getCitiesPaginator(string $query, int $page, int $itemsPerType): PagerfantaInterface
    {
        /** @var CityElasticaRepository $repo */
        $repo = $this->repositoryManager->getRepository(City::class);

        return $this->atPage($repo->findWithHighlightsPaginated($query), $page, $itemsPerType);
    }

    /**
     * @return PagerfantaInterface<HybridResult<Place>>
     */
    private function getPlacesPaginator(string $query, ?City $near, int $page, int $itemsPerType): PagerfantaInterface
    {
        /** @var PlaceElasticaRepository $repo */
        $repo = $this->repositoryManager->getRepository(Place::class);

        return $this->atPage($repo->findWithHighlightsPaginated($query, $near), $page, $itemsPerType);
    }

    /**
     * @return PagerfantaInterface<HybridResult<User>>
     */
    private function getUsersPaginator(string $query, int $page, int $itemsPerType): PagerfantaInterface
    {
        /** @var UserElasticaRepository $repo */
        $repo = $this->repositoryManager->getRepository(User::class);

        return $this->atPage($repo->findWithHighlightsPaginated($query), $page, $itemsPerType);
    }

    /**
     * @return PagerfantaInterface<HybridResult<Tag>>
     */
    private function getTagsPaginator(string $query, int $page, int $itemsPerType): PagerfantaInterface
    {
        /** @var TagElasticaRepository $repo */
        $repo = $this->repositoryManager->getRepository(Tag::class);

        return $this->atPage($repo->findWithHighlightsPaginated($query), $page, $itemsPerType);
    }

    /**
     * The types run out at different pages: past its last one, a type has no hits instead of
     * failing the page of the others.
     *
     * @template T
     *
     * @param PagerfantaInterface<T> $paginator
     *
     * @return PagerfantaInterface<T>
     */
    private function atPage(PagerfantaInterface $paginator, int $page, int $itemsPerType): PagerfantaInterface
    {
        $paginator->setMaxPerPage($itemsPerType);
        $paginator->setAllowOutOfRangePages(true);
        $paginator->setCurrentPage($page);

        return $paginator;
    }

    /**
     * @param PagerfantaInterface<HybridResult<Event>> $paginator
     *
     * @return list<SearchResult>
     */
    private function transformEventResults(PagerfantaInterface $paginator): array
    {
        /** @var list<HybridResult<Event>> $hits */
        $hits = iterator_to_array($paginator, false);
        // Asked on each keystroke, uncached: their sessions (NextSessionLabel), venues and cities in a query each
        $this->eventRepository->loadAllEager(array_map(static fn (HybridResult $hit): Event => $hit->getTransformed(), $hits), ['view' => 'events:search:suggestions']);

        $results = [];
        foreach ($hits as $result) {
            $event = $result->getTransformed();
            $highlights = $result->getResult()->getHighlights();

            $results[] = new SearchResult(
                id: 'event-' . $event->getId(),
                type: 'events',
                category: 'Événements',
                label: $event->getName(),
                shortDescription: $event->getPlace()?->getName() ?? '',
                description: NextSessionLabel::of($event),
                url: $this->urlGenerator->generate('app_event_details', [
                    'slug' => $event->getSlug(),
                    'id' => $event->getId(),
                    'location' => $event->getLocationSlug(),
                ]),
                highlightResult: [
                    'label' => [
                        'value' => $highlights['name'][0] ?? $event->getName(),
                    ],
                    'shortDescription' => [
                        'value' => $highlights['place.name'][0] ?? ($event->getPlace()?->getName() ?? ''),
                    ],
                ],
            );
        }

        return $results;
    }

    /**
     * @param PagerfantaInterface<HybridResult<City>> $paginator
     *
     * @return list<SearchResult>
     */
    private function transformCityResults(PagerfantaInterface $paginator): array
    {
        $results = [];
        foreach ($paginator as $result) {
            /** @var City $city */
            $city = $result->getTransformed();
            $highlights = $result->getResult()->getHighlights();

            $results[] = new SearchResult(
                id: 'city-' . $city->getId(),
                type: 'cities',
                category: 'Villes',
                label: $city->getName(),
                shortDescription: $city->getCountry()?->getName() ?? '',
                description: null !== $city->getPopulation()
                    ? $this->formatCount('{count, plural, one {# habitant} other {# habitants}}', $city->getPopulation())
                    : null,
                url: $this->urlGenerator->generate('app_location_index', ['location' => $city->getSlug()]),
                highlightResult: [
                    'label' => [
                        'value' => $highlights['name'][0] ?? $city->getName(),
                    ],
                    'shortDescription' => [
                        'value' => $highlights['country.name'][0] ?? ($city->getCountry()?->getName() ?? ''),
                    ],
                ],
            );
        }

        return $results;
    }

    /**
     * The venues, those without events to come too: their page says so.
     *
     * @param PagerfantaInterface<HybridResult<Place>> $paginator
     *
     * @return list<SearchResult>
     */
    private function transformPlaceResults(PagerfantaInterface $paginator): array
    {
        /** @var list<HybridResult<Place>> $hits */
        $hits = iterator_to_array($paginator, false);
        // Asked on each keystroke, uncached: their cities and countries (the link) in a query each
        $this->placeRepository->loadAllEager(array_map(static fn (HybridResult $hit): Place => $hit->getTransformed(), $hits), ['view' => 'places:search:list']);

        $results = [];
        foreach ($hits as $result) {
            $place = $result->getTransformed();
            $highlights = $result->getResult()->getHighlights();
            $town = $place->getCityName() ?? $place->getCity()?->getName() ?? $place->getCountry()?->getName() ?? '';

            $results[] = new SearchResult(
                id: 'place-' . $place->getId(),
                type: 'places',
                category: 'Lieux',
                label: (string) $place->getName(),
                shortDescription: $town,
                description: $this->formatCount('{count, plural, =0 {Aucune sortie à venir} one {# sortie à venir} other {# sorties à venir}}', $place->getUpcomingEvents()),
                url: $this->urlGenerator->generate('app_agenda_by_place', [
                    'location' => $place->getLocationSlug(),
                    'placeSlug' => $place->getSlug(),
                ]),
                highlightResult: [
                    'label' => [
                        'value' => $highlights['name'][0] ?? $place->getName(),
                    ],
                    'shortDescription' => [
                        'value' => $highlights['cityName'][0] ?? $town,
                    ],
                ],
            );
        }

        return $results;
    }

    /**
     * @param PagerfantaInterface<HybridResult<User>> $paginator
     *
     * @return list<SearchResult>
     */
    private function transformUserResults(PagerfantaInterface $paginator): array
    {
        $results = [];
        foreach ($paginator as $result) {
            /** @var User $user */
            $user = $result->getTransformed();
            $highlights = $result->getResult()->getHighlights();

            // Only what the member's public profile shows: never their first or last name
            $memberSince = $user->getCreatedAt()?->format('Y');
            $shortDescription = null !== $memberSince ? 'Membre depuis ' . $memberSince : '';

            $results[] = new SearchResult(
                id: 'user-' . $user->getId(),
                type: 'users',
                category: 'Membres',
                label: $user->getUsername(),
                shortDescription: $shortDescription,
                description: $this->formatCount('{count, plural, one {# événement} other {# événements}}', $user->getUserEvents()->count()),
                url: $this->urlGenerator->generate('app_user_index', ['slug' => $user->getSlug(), 'id' => $user->getId()]),
                highlightResult: [
                    'label' => [
                        'value' => $highlights['username'][0] ?? $user->getUsername(),
                    ],
                ],
            );
        }

        return $results;
    }

    /**
     * @param PagerfantaInterface<HybridResult<Tag>> $paginator
     *
     * @return list<SearchResult>
     */
    private function transformTagResults(PagerfantaInterface $paginator): array
    {
        $results = [];
        foreach ($paginator as $result) {
            /** @var Tag $tag */
            $tag = $result->getTransformed();
            $highlights = $result->getResult()->getHighlights();

            $results[] = new SearchResult(
                id: 'tag-' . $tag->getId(),
                type: 'tags',
                category: 'Catégories',
                label: $tag->getName(),
                shortDescription: '',
                description: null,
                url: $this->urlGenerator->generate('app_agenda_by_tag', [
                    'location' => 'france',
                    'tagSlug' => $tag->getSlug(),
                    'tagId' => $tag->getId(),
                ]),
                highlightResult: [
                    'label' => [
                        'value' => $highlights['name'][0] ?? $tag->getName(),
                    ],
                ],
            );
        }

        return $results;
    }

    /**
     * Agrees the noun with the count and groups thousands the French way ("1 habitant", "12 345 habitants").
     */
    private function formatCount(string $pattern, int $count): string
    {
        return MessageFormatter::formatMessage('fr', $pattern, ['count' => $count])
            ?: throw new RuntimeException(intl_get_error_message());
    }
}
