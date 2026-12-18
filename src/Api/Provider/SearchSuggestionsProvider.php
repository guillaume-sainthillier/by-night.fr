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
use ApiPlatform\State\ProviderInterface;
use App\Api\ApiResource\SearchResult;
use App\Api\Factory\SearchResultFactory;
use App\App\LazyLocationFactory;
use App\App\Location;
use App\Entity\City;
use App\Entity\Event;
use App\Repository\CityRepository;
use App\Repository\EventRepository;
use Doctrine\ORM\QueryBuilder;

/**
 * What the global search shows before a word is typed, around the city of the visitor when the page knows one: the
 * categories of its events to come, then its top events of the week. Without a city, the biggest cities of France and
 * its top events of the week.
 *
 * @implements ProviderInterface<SearchResult>
 */
final readonly class SearchSuggestionsProvider implements ProviderInterface
{
    private const int CHIPS = 8;

    private const int EVENTS = 5;

    /**
     * The location of a visitor without a city, as the URLs name it.
     */
    private const string DEFAULT_COUNTRY = 'france';

    public function __construct(
        private LazyLocationFactory $lazyLocationFactory,
        private EventRepository $eventRepository,
        private CityRepository $cityRepository,
        private SearchResultFactory $searchResultFactory,
    ) {
    }

    /**
     * @return list<SearchResult>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        // A slug the page sends back, which may name a city renamed or merged since: no city then
        $location = $this->lazyLocationFactory->createWithCitySlug($context['filters']['city'] ?? null);

        if (null === $location) {
            return [
                ...$this->cityResults(),
                ...$this->eventResults($this->lazyLocationFactory->createWithLazyCountry(self::DEFAULT_COUNTRY)),
            ];
        }

        return [
            ...$this->categoryResults($location->getCity()),
            ...$this->eventResults($location),
        ];
    }

    /**
     * @return list<SearchResult>
     */
    private function categoryResults(City $city): array
    {
        return array_map(fn (array $row): SearchResult => $this->searchResultFactory->tag($row[0], (string) $city->getSlug(), (string) (int) $row['events']), $this->eventRepository->findUpcomingCategoriesOfCity($city, self::CHIPS));
    }

    /**
     * @return list<SearchResult>
     */
    private function cityResults(): array
    {
        return array_map($this->searchResultFactory->cityChip(...), $this->cityRepository->findBiggestOfCountry(self::DEFAULT_COUNTRY, self::CHIPS));
    }

    /**
     * The top events of the week, those to come when the week has none.
     *
     * @return list<SearchResult>
     */
    private function eventResults(Location $location): array
    {
        $group = 'Cette semaine ' . $location->getAtName();
        $events = $this->findEvents($this->eventRepository->findTopEventsQueryBuilder($location));
        if ([] === $events) {
            $group = 'Prochainement ' . $location->getAtName();
            $events = $this->findEvents($this->eventRepository->findUpcomingEvents($location));
        }

        return array_map(fn (Event $event): SearchResult => $this->searchResultFactory->event($event, $group), $events);
    }

    /**
     * @return list<Event>
     */
    private function findEvents(QueryBuilder $queryBuilder): array
    {
        // Both queries join the place as "p": its name and its city (the link of the event) come with the event
        /** @var list<Event> $events */
        $events = $queryBuilder
            ->addSelect('p', 'suggestion_city')
            ->leftJoin('p.city', 'suggestion_city')
            ->setMaxResults(self::EVENTS)
            ->getQuery()
            ->getResult();
        // Their sessions in one query, for NextSessionLabel
        $this->eventRepository->loadAllEager($events, ['view' => 'events:search:suggestions']);

        return $events;
    }
}
