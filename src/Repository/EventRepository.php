<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Repository;

use App\App\Location;
use App\Contracts\DtoFindableRepositoryInterface;
use App\Contracts\MultipleEagerLoaderInterface;
use App\Doctrine\Query\IndexHintWalker;
use App\Dto\EventDto;
use App\Entity\City;
use App\Entity\Country;
use App\Entity\Event;
use App\Entity\Place;
use App\Entity\Publisher;
use App\Entity\Tag;
use App\Entity\UpcomingCategory;
use App\Entity\User;
use App\Entity\UserEvent;
use App\Enum\Category;
use App\Enum\DuplicateReason;
use App\Enum\EventExportScope;
use App\Enum\EventListSort;
use App\Enum\EventStatus;
use App\Enum\PersonalEventFilter;
use App\Enum\SortOrder;
use App\Manager\PreloadManager;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Silarhi\CursorPagination\Configuration\OrderConfiguration;
use Silarhi\CursorPagination\Configuration\OrderConfigurations;
use Silarhi\CursorPagination\Pagination\CursorPagination;
use Silarhi\TimeBundle\Calendar\AppCalendar;
use SortDirection;

/**
 * @extends ServiceEntityRepository<Event>
 *
 * @implements DtoFindableRepositoryInterface<EventDto, Event>
 * @implements MultipleEagerLoaderInterface<Event>
 *
 * @method Event|null find($id, $lockMode = null, $lockVersion = null)
 * @method Event|null findOneBy(array $criteria, array $orderBy = null)
 * @method Event[]    findAll()
 * @method Event[]    findBy(array $criteria, array $orderBy = null, int $limit = null, $offset = null)
 */
final class EventRepository extends ServiceEntityRepository implements DtoFindableRepositoryInterface, MultipleEagerLoaderInterface
{
    use DtoFindableTrait;

    /** How long the counts and highlights of the portals may lag behind the events */
    private const int PORTAL_CACHE_TTL = 3600;

    /** How the price of a free event starts, lowercased (see countUserCalendarHabits()) */
    private const array FREE_PRICE_PREFIXES = ['gratuit', 'entrée gratuite', 'entrée libre'];

    public function __construct(
        ManagerRegistry $registry,
        private readonly PreloadManager $preloadManager,
        private readonly ClockInterface $clock,
        private readonly AppCalendar $calendar,
    ) {
        parent::__construct($registry, Event::class);
    }

    public function loadAllEager(array $entities, array $context = []): void
    {
        $entityIds = array_map(static fn (Event $entity) => $entity->getId(), $entities);
        if ([] === $entityIds) {
            return;
        }

        $view = $context['view'] ?? null;

        $loadTimesheets = fn () => $this
            ->createQueryBuilder('e')
            ->select('PARTIAL e.{id}')
            ->addSelect('t')
            ->leftJoin('e.timesheets', 't')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $entityIds)
            ->getQuery()
            ->execute();

        $loadCategories = fn () => $this
            ->preloadManager
            ->preloadEntities(Tag::class, array_map(static fn (Event $entity) => $entity->getSourceCategory()?->getId(), $entities));

        $loadThemes = fn () => $this
            ->createQueryBuilder('e')
            ->select('PARTIAL e.{id}')
            ->addSelect('t')
            ->leftJoin('e.themes', 't')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $entityIds)
            ->getQuery()
            ->execute();

        $loadPlaces = fn () => $this
            ->preloadManager
            ->preloadEntities(Place::class, array_map(static fn (Event $entity) => $entity->getPlace()?->getId(), $entities));

        $loadCities = fn () => $this
            ->preloadManager
            ->preloadEntities(City::class, array_map(static fn (Event $entity) => $entity->getPlace()?->getCity()?->getId(), $entities));

        // The cards show the picture a canonical borrows from its family
        $loadPictureLenders = fn () => $this
            ->preloadManager
            ->preloadEntities(Event::class, array_map(static fn (Event $entity) => $entity->getPictureFrom()?->getId(), $entities));

        $loadUsers = fn () => $this
            ->preloadManager
            ->preloadEntities(User::class, array_map(static fn (Event $entity) => $entity->getUser()?->getId(), $entities));

        $loadPublishers = fn () => $this
            ->preloadManager
            ->preloadEntities(Publisher::class, array_map(static fn (Event $entity) => $entity->getPublisher()?->getId(), $entities));

        if (\in_array($view, [
            'events:widget:next-events',
            'events:widget:similar-events',
            'events:user:list',
            'events:personal-space:list',
            'events:search:list',
        ], true)) {
            $loadTimesheets();
            $loadUsers();
            $loadPublishers();
            $loadPictureLenders();
        }

        if (\in_array($view, [
            'events:widget:next-events',
            'events:widget:similar-events',
            'events:user:list',
            'events:personal-space:list',
            'events:search:list',
            'elasticsearch:document',
        ], true)) {
            $loadPlaces();
            $loadCities();
        }

        // Cards and rows of the portals and the agenda: dates, venue, city and category, no author
        if (\in_array($view, ['events:portal:list', 'events:agenda:list'], true)) {
            $loadTimesheets();
            $loadPlaces();
            $loadCities();
            $loadCategories();
            $loadPictureLenders();
        }

        // The header search and its suggestions (/api/search, /api/search/suggestions): the next session
        // (NextSessionLabel), the venue and the city of the link, not a query per event on each keystroke
        if ('events:search:suggestions' === $view) {
            $loadTimesheets();
            $loadPlaces();
            $loadCities();
        }

        // The organizer's list names the category under each event
        if ('events:personal-space:list' === $view) {
            $loadCategories();
        }

        if ('elasticsearch:document' === $view) {
            // Load themes before categories to avoid multiple queries for categories when themes are loaded
            $loadThemes();
            $loadCategories();
            // Sessions are indexed, one per timesheet
            $loadTimesheets();
        }

        if ('events:import' === $view) {
            // Merge path (EventEntityFactory::syncTimesheets / syncThemes) reads both
            // collections of every existing event: initialize them with one batched
            // query each instead of two lazy loads per event.
            $loadTimesheets();
            $loadThemes();
        }

        if ('admin:index' === $view) {
            $loadPlaces();
            $loadUsers();
        }
    }

    /**
     * {@inheritDoc}
     *
     * @return Event[]
     */
    public function findAllByDtos(array $dtos, bool $eager): array
    {
        $qb = $this->createQueryBuilder('e');

        $this->addDtosToQueryBuilder($qb, 'e', $dtos);

        $entityIdsWheres = [];
        foreach ($dtos as $dto) {
            if (null === $dto->entityId) {
                continue;
            }

            $entityIdsWheres[$dto->entityId] = true;
        }

        if ([] !== $entityIdsWheres) {
            $qb
                ->orWhere('e.id IN (:ids)')
                ->setParameter('ids', array_keys($entityIdsWheres));
        }

        if (0 === \count($qb->getParameters())) {
            return [];
        }

        /** @var Event[] $events */
        $events = $qb
            ->getQuery()
            ->execute();

        $this->loadAllEager($events, ['view' => 'events:import']);

        return $events;
    }

    /**
     * The events imported from these records of a source.
     *
     * @param list<string> $externalIds
     *
     * @return Event[]
     */
    public function findByExternalIds(string $externalOrigin, array $externalIds): array
    {
        if ([] === $externalIds) {
            return [];
        }

        return $this
            ->createQueryBuilder('e')
            ->where('e.externalOrigin = :externalOrigin')
            ->andWhere('e.externalId IN (:externalIds)')
            ->setParameter('externalOrigin', $externalOrigin)
            // Numeric ids must stay strings, see DtoFindableTrait
            ->setParameter('externalIds', $externalIds, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();
    }

    /**
     * Rows whose family may have changed once the given events were imported: the
     * events themselves, their current canonical (they may have left its family) and
     * their current duplicates (they may have left theirs). Timesheets are not loaded:
     * most batches stop there, with no family to rebuild.
     *
     * @param int[] $eventIds
     *
     * @return Event[]
     */
    public function findFamilyCandidates(array $eventIds): array
    {
        if ([] === $eventIds) {
            return [];
        }

        // The canonicals first, by primary key: as a subquery OR-ed with the two other
        // conditions, it kept MySQL from using any index, and every import batch scanned
        // the whole duplicate_of index (~2.4M rows, ~4 s). Two plain INs merge both indexes.
        $canonicalIds = $this
            ->createQueryBuilder('d')
            ->select('IDENTITY(d.duplicateOf)')
            ->where('d.id IN (:ids)')
            ->andWhere('d.duplicateOf IS NOT NULL')
            ->setParameter('ids', $eventIds)
            ->getQuery()
            ->getSingleColumnResult();

        return $this
            ->createQueryBuilder('e')
            ->where('e.id IN (:ids)')
            ->orWhere('e.duplicateOf IN (:eventIds)')
            ->setParameter('ids', array_values(array_unique([...$eventIds, ...array_map(intval(...), $canonicalIds)])))
            ->setParameter('eventIds', $eventIds)
            ->orderBy('e.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Among the given identity hashes, the ones shared by at least two rows.
     *
     * @param string[] $hashes
     *
     * @return string[]
     */
    public function findSharedIdentityHashes(array $hashes): array
    {
        if ([] === $hashes) {
            return [];
        }

        $rows = $this
            ->createQueryBuilder('e')
            ->select('e.identityHash AS hash')
            ->where('e.identityHash IN (:hashes)')
            ->groupBy('e.identityHash')
            ->having('COUNT(e.id) > 1')
            ->setParameter('hashes', $hashes)
            ->getQuery()
            ->getScalarResult();

        return array_column($rows, 'hash');
    }

    /**
     * Every member of the given families, in id order, timesheets not loaded.
     *
     * @param string[] $hashes
     *
     * @return Event[]
     */
    public function findAllByIdentityHashes(array $hashes): array
    {
        if ([] === $hashes) {
            return [];
        }

        return $this
            ->createQueryBuilder('e')
            ->where('e.identityHash IN (:hashes)')
            ->setParameter('hashes', $hashes)
            ->orderBy('e.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The given canonicals and every row pointing at them, timesheets loaded in the
     * same query.
     *
     * @param int[] $canonicalIds
     *
     * @return Event[]
     */
    public function findFamiliesWithTimesheets(array $canonicalIds): array
    {
        if ([] === $canonicalIds) {
            return [];
        }

        return $this
            ->createQueryBuilder('e')
            ->addSelect('t')
            ->leftJoin('e.timesheets', 't')
            ->where('e.id IN (:ids)')
            ->orWhere('e.duplicateOf IN (:ids)')
            ->setParameter('ids', $canonicalIds)
            ->orderBy('e.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The venues where at least two sources list an event that is not over: the only ones where the same show can
     * be imported twice (App\Import\CrossSource\CrossSourceDuplicateFinder).
     *
     * @return list<int>
     */
    public function findPlaceIdsListedBySeveralSources(DateTimeImmutable $from): array
    {
        $ids = $this
            ->createQueryBuilder('e')
            ->select('IDENTITY(e.place) AS placeId')
            ->where('e.fromData IS NOT NULL')
            ->andWhere('e.endDate >= :from')
            ->andWhere('e.place IS NOT NULL')
            ->groupBy('e.place')
            ->having('COUNT(DISTINCT e.fromData) > 1')
            ->orderBy('placeId', SortDirection::Ascending)
            ->setParameter('from', $from->format('Y-m-d'))
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * The imported events of these venues that are not over, as plain rows: enough to compare their titles and
     * dates before loading the few that look alike, and to tell the rows the comparison leaves out (duplicates linked
     * by hand, events taken back by their source) from those it covers.
     *
     * @param list<int> $placeIds
     *
     * @return list<array{id: int, placeId: int, fromData: string, name: string|null, startDate: DateTimeImmutable|null, endDate: DateTimeImmutable|null, placeName: string|null, cityName: string|null, duplicateOfId: int|null, duplicateReason: DuplicateReason|null, identityHash: string|null, canonicalIdentityHash: string|null, status: EventStatus|null, draft: bool}>
     */
    public function findImportedRowsAtPlaces(array $placeIds, DateTimeImmutable $from): array
    {
        if ([] === $placeIds) {
            return [];
        }

        /** @var list<array{id: int, placeId: int|string, fromData: string, name: string|null, startDate: DateTimeImmutable|null, endDate: DateTimeImmutable|null, placeName: string|null, cityName: string|null, duplicateOfId: int|string|null, duplicateReason: DuplicateReason|null, identityHash: string|null, canonicalIdentityHash: string|null, status: EventStatus|null, draft: bool|null}> $rows */
        $rows = $this
            ->createQueryBuilder('e')
            ->select('e.id, IDENTITY(e.place) AS placeId, e.fromData, e.name, e.startDate, e.endDate, p.name AS placeName, c.name AS cityName')
            ->addSelect('IDENTITY(e.duplicateOf) AS duplicateOfId, e.duplicateReason, e.identityHash, d.identityHash AS canonicalIdentityHash, e.status, e.draft')
            ->join('e.place', 'p')
            ->leftJoin('p.city', 'c')
            ->leftJoin('e.duplicateOf', 'd')
            ->where('e.place IN (:places)')
            ->andWhere('e.fromData IS NOT NULL')
            ->andWhere('e.endDate >= :from')
            ->orderBy('e.id', SortDirection::Ascending)
            ->setParameter('places', $placeIds)
            ->setParameter('from', $from->format('Y-m-d'))
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'placeId' => (int) $row['placeId'],
            'duplicateOfId' => null !== $row['duplicateOfId'] ? (int) $row['duplicateOfId'] : null,
            'draft' => (bool) $row['draft'],
        ] + $row, $rows);
    }

    /**
     * These events, their timesheets loaded in the same query.
     *
     * @param list<int> $ids
     *
     * @return Event[]
     */
    public function findWithTimesheets(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this
            ->createQueryBuilder('e')
            ->addSelect('t', 'p')
            ->leftJoin('e.timesheets', 't')
            ->leftJoin('e.place', 'p')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * The events of the search index, paged by id by App\Elasticsearch\Pager\EventPagerProvider.
     */
    public function createIsActiveQueryBuilder(): QueryBuilder
    {
        return $this
            ->createQueryBuilder('e')
            ->where('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false');
    }

    /**
     * The events waiting for the image their source gives: never stored, or lost, and not taken down on request
     * (EventImageRemover), which is not downloaded again.
     *
     * @param DateTimeInterface|null $endingFrom only the events not over by that day
     */
    public function createWaitingForImageQueryBuilder(?DateTimeInterface $endingFrom = null): QueryBuilder
    {
        $queryBuilder = $this
            ->createQueryBuilder('e')
            ->where('e.url IS NOT NULL')
            ->andWhere("e.imageSystem.name IS NULL OR e.imageSystem.name = ''")
            ->andWhere('e.imageRemovedAt IS NULL');

        if (null !== $endingFrom) {
            $queryBuilder
                ->andWhere('e.endDate >= :ending_from')
                ->setParameter('ending_from', $endingFrom->format('Y-m-d'));
        }

        return $queryBuilder;
    }

    public function countWaitingForImage(?DateTimeInterface $endingFrom = null): int
    {
        return (int) $this->createWaitingForImageQueryBuilder($endingFrom)
            ->select('COUNT(e.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The publisher's events an export covers, by id: page through them with findExportPage(). The search and the
     * status filter are those of its list when the export was started from it (findAllByPublisherQueryBuilder()).
     */
    public function createExportQueryBuilder(Publisher $publisher, EventExportScope $scope, ?string $q = null, ?PersonalEventFilter $filter = null): QueryBuilder
    {
        $qb = $this->createPublisherQueryBuilder($publisher);

        if (null !== $q && '' !== $q) {
            $qb->andWhere('e.name LIKE :q OR e.placeName LIKE :q OR e.placeCity LIKE :q OR e.description LIKE :q')
                ->setParameter('q', '%' . $q . '%');
        }

        if (null !== $filter) {
            $qb->andWhere($this->personalEventCondition($filter));
        }

        $today = $this->calendar->today();

        return match ($scope) {
            EventExportScope::All => $qb,
            EventExportScope::Upcoming => $qb->andWhere('e.endDate >= :today')->setParameter('today', $today),
            EventExportScope::Past => $qb->andWhere('e.endDate < :today')->setParameter('today', $today),
            EventExportScope::Drafts => $qb->andWhere('e.draft = true'),
        };
    }

    /**
     * A page of an export's events (createExportQueryBuilder()), after the id the previous page ended on.
     *
     * @return list<Event>
     */
    public function findExportPage(QueryBuilder $qb, int $afterId, int $size): array
    {
        return (clone $qb)
            ->leftJoin('e.sourceCategory', 'category')->addSelect('category')
            ->leftJoin('e.placeCountry', 'placeCountry')->addSelect('placeCountry')
            ->andWhere('e.id > :after')
            ->setParameter('after', $afterId)
            ->orderBy('e.id', SortDirection::Ascending)
            ->setMaxResults($size)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<string> the references the publisher gave its events (Event::$externalReference)
     */
    public function findReferencesOf(Publisher $publisher): array
    {
        return $this->createQueryBuilder('e')
            ->select('e.externalReference')
            ->where('e.publisher = :publisher')
            ->andWhere('e.externalReference IS NOT NULL')
            ->setParameter('publisher', $publisher->getId())
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * The publisher's event it gave this reference (Event::$externalReference), whatever its case.
     */
    public function findOneByPublisherAndReference(Publisher $publisher, string $reference): ?Event
    {
        return $this->createQueryBuilder('e')
            ->where('e.publisher = :publisher')
            ->andWhere('LOWER(e.externalReference) = :reference')
            ->setParameter('publisher', $publisher->getId())
            ->setParameter('reference', mb_strtolower($reference))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The event whose picture, from its member or its source, is stored under that file name.
     */
    public function findOneByImageName(string $name): ?Event
    {
        /* @var Event|null */
        return $this
            ->createQueryBuilder('e')
            ->where('e.image.name = :name OR e.imageSystem.name = :name')
            ->setParameter('name', $name)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The event with the place, city and country its URL and page are built from, in one query.
     * The city's parent is joined too: it targets the AdminZone inheritance root, which Doctrine
     * cannot proxy, so hydrating a city without it loads it with a query of its own.
     */
    public function findOneWithPlace(int $id): ?Event
    {
        return $this
            ->createQueryBuilder('e')
            ->addSelect('p', 'city', 'cityParent', 'country')
            ->leftJoin('e.place', 'p')
            ->leftJoin('p.city', 'city')
            ->leftJoin('city.parent', 'cityParent')
            ->leftJoin('p.country', 'country')
            ->where('e.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Highest id of the table, drafts and duplicates included.
     */
    public function findMaxId(): int
    {
        return (int) $this
            ->createQueryBuilder('e')
            ->select('MAX(e.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countActiveEvents(): int
    {
        return (int) $this
            ->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->where('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->getQuery()
            ->enableResultCache(86400) // 1 day
            ->getSingleScalarResult();
    }

    /**
     * What the members published themselves, imports aside: their events and how many publishers they come from.
     *
     * @return array{events: int, organizers: int}
     */
    public function getMemberTotals(): array
    {
        $totals = $this
            ->createQueryBuilder('e')
            ->select('COUNT(e.id) AS events', 'COUNT(DISTINCT IDENTITY(e.publisher)) AS organizers')
            ->where('e.publisher IS NOT NULL')
            ->andWhere('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->getQuery()
            // Reads every member event (~0.4 s): a key figure of the page, one day old at most
            ->enableResultCache(86400) // 1 day
            ->getSingleResult();

        return ['events' => (int) $totals['events'], 'organizers' => (int) $totals['organizers']];
    }

    /**
     * Published events ending on or after $since: the ones whose page is worth indexing.
     *
     * @return CursorPagination<array{slug: string, id: int, updatedAt: ?DateTimeImmutable, endDate: DateTimeImmutable, city_slug: ?string, country_slug: string}>
     */
    public function findAllSiteMap(DateTimeInterface $since, int $batchSize): CursorPagination
    {
        $queryBuilder = $this
            ->createQueryBuilder('e')
            ->select('e.slug, e.id, e.updatedAt, e.endDate, c.slug AS city_slug, c3.slug AS country_slug')
            ->join('e.place', 'p')
            ->leftJoin('p.city', 'c')
            ->join('p.country', 'c3')
            ->where('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->andWhere('e.endDate >= :since')
            ->setParameter('since', $since->format('Y-m-d'));

        // Newest first on the primary key: a cursor on (endDate, id) sorts the whole remaining
        // date range again on every page, no index serving that order (334 s against 8 s here)
        return new CursorPagination(
            $queryBuilder,
            new OrderConfigurations(new OrderConfiguration('e.id', static fn (array $event): int => $event['id'], orderAscending: false)),
            $batchSize,
            fetchJoinCollection: false,
        );
    }

    /**
     * The publisher's events, drafts included, in the order asked (the newest first by default): its list in the
     * personal space. The events alike on the column sorted on (a name, a day) keep the newest first.
     */
    public function findAllByPublisherQueryBuilder(
        Publisher $publisher,
        ?string $q = null,
        ?PersonalEventFilter $filter = null,
        EventListSort $sort = EventListSort::DEFAULT,
        ?SortOrder $order = null,
    ): QueryBuilder {
        $qb = $this
            ->createPublisherQueryBuilder($publisher)
            ->orderBy($sort->getExpression(), ($order ?? $sort->getFirstOrder())->toDirection());
        if (EventListSort::CreatedAt !== $sort) {
            $qb->addOrderBy('e.id', SortDirection::Descending);
        }

        if ($q) {
            $qb->andWhere('e.name LIKE :q OR e.placeName LIKE :q OR e.placeCity LIKE :q OR e.description LIKE :q')
                ->setParameter('q', '%' . $q . '%');
        }

        if (null !== $filter) {
            $qb->andWhere($this->personalEventCondition($filter));
        }

        return $qb;
    }

    /**
     * How many events the publishers the member manages have ("total"), and how many of them each filter keeps (keyed
     * by the filter's value), in one query: what their profile counts.
     *
     * @return array<string, int>
     */
    public function countManagedByAndFilter(User $user): array
    {
        return $this->countByFilter($this->createManagedByQueryBuilder($user));
    }

    /**
     * How many events the publisher has ("total"), and how many of them each filter of its list keeps (keyed by the
     * filter's value), in one query.
     *
     * @return array<string, int>
     */
    public function countByPublisherAndFilter(Publisher $publisher): array
    {
        return $this->countByFilter($this->createPublisherQueryBuilder($publisher));
    }

    /**
     * @return array<string, int>
     */
    private function countByFilter(QueryBuilder $events): array
    {
        $qb = $events->select('COUNT(e.id) AS total');

        foreach (PersonalEventFilter::cases() as $filter) {
            // Not aliased by the bare value: "hidden" is a DQL keyword
            $qb->addSelect(\sprintf('SUM(CASE WHEN %s THEN 1 ELSE 0 END) AS %sCount', $this->personalEventCondition($filter), $filter->value));
        }

        /** @var array<string, int|string|null> $row SUM() is NULL when the user has no event */
        $row = $qb->getQuery()->getSingleResult();

        $counts = ['total' => (int) $row['total']];
        foreach (PersonalEventFilter::cases() as $filter) {
            $counts[$filter->value] = (int) $row[$filter->value . 'Count'];
        }

        return $counts;
    }

    /**
     * Those of the given events that are the publisher's.
     *
     * @param list<int> $ids
     *
     * @return list<Event>
     */
    public function findByPublisherAndIds(Publisher $publisher, array $ids): array
    {
        return $this->createPublisherQueryBuilder($publisher)
            ->andWhere('e.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getResult();
    }

    /**
     * The publisher's events, drafts and those folded into another one's page included.
     */
    private function createPublisherQueryBuilder(Publisher $publisher): QueryBuilder
    {
        return $this->createQueryBuilder('e')
            ->where('e.publisher = :publisher')
            ->setParameter('publisher', $publisher->getId());
    }

    /**
     * The events of the publishers the member manages (Publisher::isManagedBy()).
     */
    private function createManagedByQueryBuilder(User $user): QueryBuilder
    {
        return $this->createQueryBuilder('e')
            ->join('e.publisher', 'publisher')
            ->where('publisher.owner = :manager')
            ->setParameter('manager', $user->getId());
    }

    /**
     * The DQL condition of a filter of an organizer's list, shared by the list and its counts so that they agree.
     */
    private function personalEventCondition(PersonalEventFilter $filter): string
    {
        return match ($filter) {
            PersonalEventFilter::Visible => 'e.draft = false',
            PersonalEventFilter::Hidden => 'e.draft = true',
            PersonalEventFilter::Cancelled => \sprintf("e.status = '%s'", EventStatus::Cancelled->value),
        };
    }

    /**
     * The countries with published events to come, the busiest first, as last counted by UpcomingEventCounter.
     *
     * @return list<array{id: string, displayName: string, atDisplayName: string, slug: string, events: int|string}> id is the ISO 3166 code
     */
    public function getCountryEvents(): array
    {
        return $this
            ->getEntityManager()
            ->createQueryBuilder()
            ->select('c.id, c.displayName, c.atDisplayName, c.slug, c.upcomingEvents AS events')
            ->from(Country::class, 'c')
            ->where('c.upcomingEvents > 0')
            ->orderBy('c.upcomingEvents', SortDirection::Descending)
            ->getQuery()
            ->getScalarResult();
    }

    /**
     * Import sources used by events, sorted by name. Events created by hand (no source) are left out.
     *
     * @return list<string>
     */
    public function findDistinctFromData(): array
    {
        return $this
            ->createQueryBuilder('e')
            ->select('DISTINCT e.fromData')
            ->where('e.fromData IS NOT NULL')
            ->orderBy('e.fromData', SortDirection::Ascending)
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * The number of published events of a member's calendar on each day, by the day they start: a night out that ends
     * after midnight (over a quarter of the calendars' events) belongs to the evening it began.
     *
     * @return array<string, int> keyed by date (Y-m-d), in order
     */
    public function countUserEventsByDay(User $user): array
    {
        /** @var list<array{day: DateTimeInterface|string, events: int|string}> $rows */
        $rows = $this->createUserCalendarQueryBuilder($user)
            ->select('e.startDate AS day', 'COUNT(e.id) AS events')
            ->andWhere('e.startDate IS NOT NULL')
            ->groupBy('e.startDate')
            ->orderBy('e.startDate', SortDirection::Ascending)
            ->getQuery()
            ->getScalarResult();

        $counts = [];
        foreach ($rows as $row) {
            $day = $row['day'] instanceof DateTimeInterface ? $row['day']->format('Y-m-d') : $row['day'];
            $counts[$day] = (int) $row['events'];
        }

        return $counts;
    }

    /**
     * The cities of the venues of a member's published events, the busiest first.
     *
     * @return list<array{name: string, slug: string, events: int, firstYear: int, lastYear: int}>
     */
    public function findUserCities(User $user): array
    {
        return $this->findCitiesOf($this->createUserCalendarQueryBuilder($user));
    }

    /**
     * The cities of the venues of a publisher's events online, the busiest first.
     *
     * @return list<array{name: string, slug: string, events: int, firstYear: int, lastYear: int}>
     */
    public function findPublisherCities(Publisher $publisher): array
    {
        return $this->findCitiesOf($this->createPublisherOnlineQueryBuilder($publisher));
    }

    /**
     * @return list<array{name: string, slug: string, events: int, firstYear: int, lastYear: int}>
     */
    private function findCitiesOf(QueryBuilder $events): array
    {
        /** @var list<array{name: string, slug: string, events: int|string, first: string, last: string}> $rows */
        $rows = $events
            ->select('c.name', 'c.slug', 'COUNT(e.id) AS events', 'MIN(e.startDate) AS first', 'MAX(e.startDate) AS last')
            ->join('e.place', 'p')
            ->join('p.city', 'c')
            ->groupBy('c.id')
            ->orderBy('events', SortDirection::Descending)
            ->addOrderBy('c.name', SortDirection::Ascending)
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $row): array => [
            'name' => $row['name'],
            'slug' => $row['slug'],
            'events' => (int) $row['events'],
            'firstYear' => (int) substr($row['first'], 0, 4),
            'lastYear' => (int) substr($row['last'], 0, 4),
        ], $rows);
    }

    /**
     * The venues of a member's published events, the busiest first.
     *
     * @return list<array{name: string, slug: string, locationSlug: string, cityName: string|null, events: int}>
     */
    public function findUserPlaces(User $user, int $limit = 5): array
    {
        return $this->findPlacesOf($this->createUserCalendarQueryBuilder($user), $limit);
    }

    /**
     * The venues of a publisher's events online, the busiest first.
     *
     * @return list<array{name: string, slug: string, locationSlug: string, cityName: string|null, events: int}>
     */
    public function findPublisherPlaces(Publisher $publisher, int $limit = 5): array
    {
        return $this->findPlacesOf($this->createPublisherOnlineQueryBuilder($publisher), $limit);
    }

    /**
     * @return list<array{name: string, slug: string, locationSlug: string, cityName: string|null, events: int}>
     */
    private function findPlacesOf(QueryBuilder $events, int $limit): array
    {
        /** @var list<array{name: string, slug: string, cityName: string|null, citySlug: string|null, countrySlug: string|null, events: int|string}> $rows */
        $rows = $events
            ->select('p.name', 'p.slug', 'c.name AS cityName', 'c.slug AS citySlug', 'co.slug AS countrySlug', 'COUNT(e.id) AS events')
            ->join('e.place', 'p')
            ->leftJoin('p.city', 'c')
            ->leftJoin('p.country', 'co')
            // c and co are one row per venue: grouped by too for MySQL's ONLY_FULL_GROUP_BY
            ->groupBy('p.id, c.id, co.id')
            ->orderBy('events', SortDirection::Descending)
            ->addOrderBy('p.name', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $row): array => [
            'name' => $row['name'],
            'slug' => $row['slug'],
            // As Place::getLocationSlug(): the agenda of the venue's city, else of its country
            'locationSlug' => $row['citySlug'] ?? $row['countrySlug'] ?? 'unknown',
            'cityName' => $row['cityName'],
            'events' => (int) $row['events'],
        ], $rows);
    }

    /**
     * The categories of a member's published events, the busiest first.
     *
     * @return list<array{id: int, name: string, events: int, firstYear: int, lastYear: int}>
     */
    public function findUserCategories(User $user): array
    {
        return $this->findCategoriesOf($this->createUserCalendarQueryBuilder($user));
    }

    /**
     * The categories of a publisher's events online, the busiest first.
     *
     * @return list<array{id: int, name: string, events: int, firstYear: int, lastYear: int}>
     */
    public function findPublisherCategories(Publisher $publisher): array
    {
        return $this->findCategoriesOf($this->createPublisherOnlineQueryBuilder($publisher));
    }

    /**
     * @return list<array{id: int, name: string, events: int, firstYear: int, lastYear: int}>
     */
    private function findCategoriesOf(QueryBuilder $events): array
    {
        /** @var list<array{id: int|string, name: string, events: int|string, first: string, last: string}> $rows */
        $rows = $events
            ->select('t.id', 't.name', 'COUNT(e.id) AS events', 'MIN(e.startDate) AS first', 'MAX(e.startDate) AS last')
            ->join('e.sourceCategory', 't')
            ->groupBy('t.id')
            ->orderBy('events', SortDirection::Descending)
            ->addOrderBy('t.name', SortDirection::Ascending)
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'events' => (int) $row['events'],
            'firstYear' => (int) substr($row['first'], 0, 4),
            'lastYear' => (int) substr($row['last'], 0, 4),
        ], $rows);
    }

    /**
     * The themes a member comes back to in some categories of their published events: the ones of at least two of
     * their events, the busiest first. The themes are free text from the sources, one-offs are often noise.
     *
     * @param list<int> $categoryIds
     *
     * @return array<int, list<string>> the names of the themes, keyed by category id
     */
    public function findUserThemesByCategory(User $user, array $categoryIds, int $limit = 3): array
    {
        if ([] === $categoryIds) {
            return [];
        }

        /** @var list<array{category: int|string, name: string}> $rows */
        $rows = $this->createUserCalendarQueryBuilder($user)
            ->select('c.id AS category', 'th.name', 'COUNT(e.id) AS HIDDEN events')
            ->join('e.sourceCategory', 'c')
            ->join('e.themes', 'th')
            ->andWhere('c.id IN (:categories)')
            // A source often repeats the category among the themes
            ->andWhere('th.id <> c.id')
            ->groupBy('c.id, th.id')
            ->having('COUNT(e.id) >= 2')
            ->orderBy('events', SortDirection::Descending)
            ->addOrderBy('th.name', SortDirection::Ascending)
            ->setParameter('categories', $categoryIds)
            ->getQuery()
            ->getScalarResult();

        $themes = [];
        foreach ($rows as $row) {
            $category = (int) $row['category'];
            if (\count($themes[$category] ?? []) < $limit) {
                $themes[$category][] = $row['name'];
            }
        }

        return $themes;
    }

    /**
     * How a member fills their calendar: the published events they added $aheadDays or more before they started, and
     * the free ones (isFree()).
     *
     * @return array{addedAhead: int, free: int}
     */
    public function countUserCalendarHabits(User $user, int $aheadDays): array
    {
        $isFree = $this->isFree();

        /** @var array{addedAhead: int|string|null, free: int|string|null} $row SUM() is NULL without any event */
        $row = $this->createUserCalendarQueryBuilder($user)
            ->select(
                'SUM(CASE WHEN DATE_DIFF(e.startDate, ue.createdAt) >= :aheadDays THEN 1 ELSE 0 END) AS addedAhead',
                \sprintf('SUM(CASE WHEN %s THEN 1 ELSE 0 END) AS free', $isFree),
            )
            ->andWhere('e.startDate IS NOT NULL')
            ->setParameter('aheadDays', $aheadDays)
            ->getQuery()
            ->getSingleResult();

        return ['addedAhead' => (int) $row['addedAhead'], 'free' => (int) $row['free']];
    }

    /**
     * What a publisher's events online add up to: how many, to come, free, the "J'y vais" and the favourites they got,
     * the year of the first one, and the months of the last year they took place in.
     *
     * @return array{events: int, upcoming: int, free: int, participations: int, interests: int, firstYear: int|null, activeMonths: int}
     */
    public function getPublisherTotals(Publisher $publisher, ?DateTimeImmutable $today = null): array
    {
        $today ??= $this->calendar->today();

        /** @var array{events: int|string, upcoming: int|string|null, free: int|string|null, participations: int|string|null, interests: int|string|null, first: string|null} $row SUM() and MIN() are NULL without any event */
        $row = $this->createPublisherOnlineQueryBuilder($publisher)
            ->select(
                'COUNT(e.id) AS events',
                'SUM(CASE WHEN e.endDate >= :today THEN 1 ELSE 0 END) AS upcoming',
                \sprintf('SUM(CASE WHEN %s THEN 1 ELSE 0 END) AS free', $this->isFree()),
                'SUM(e.participations) AS participations',
                'SUM(e.interests) AS interests',
                'MIN(e.startDate) AS first',
            )
            ->setParameter('today', $today->format('Y-m-d'))
            ->getQuery()
            ->getSingleResult();

        /** @var list<DateTimeInterface|string> $days as DateTime objects or strings, depending on the platform */
        $days = $this->createPublisherOnlineQueryBuilder($publisher)
            ->select('DISTINCT e.startDate AS day')
            ->andWhere('e.startDate BETWEEN :from AND :today')
            ->setParameter('from', $today->modify('-1 year')->format('Y-m-d'))
            ->setParameter('today', $today->format('Y-m-d'))
            ->getQuery()
            ->getSingleColumnResult();

        return [
            'events' => (int) $row['events'],
            'upcoming' => (int) $row['upcoming'],
            'free' => (int) $row['free'],
            'participations' => (int) $row['participations'],
            'interests' => (int) $row['interests'],
            'firstYear' => null === $row['first'] ? null : (int) substr($row['first'], 0, 4),
            'activeMonths' => \count(array_unique(array_map(static fn (DateTimeInterface|string $day): string => $day instanceof DateTimeInterface ? $day->format('Y-m') : substr($day, 0, 7), $days))),
        ];
    }

    /**
     * @return int the number of venues of a member's published events
     */
    public function countUserPlaces(User $user): int
    {
        return (int) $this->createUserCalendarQueryBuilder($user)
            ->select('COUNT(DISTINCT p.id)')
            ->join('e.place', 'p')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * A publisher's events online, as its page lists them: published, and not folded into another one's page.
     */
    private function createPublisherOnlineQueryBuilder(Publisher $publisher): QueryBuilder
    {
        return $this
            ->createQueryBuilder('e')
            ->where('e.publisher = :publisher')
            ->andWhere('e.draft = false')
            ->andWhere('e.duplicateOf IS NULL')
            ->setParameter('publisher', $publisher->getId());
    }

    /**
     * The DQL condition of a free event: its price text starts with "Gratuit", "Entrée gratuite", "Entrée libre" or is
     * "Free", with no amount in euros ("4 € - gratuit pour les moins de 18 ans" is not). The price is free text.
     */
    private function isFree(): string
    {
        return \sprintf(
            "(%s OR LOWER(e.prices) = 'free') AND e.prices NOT LIKE '%%€%%'",
            implode(' OR ', array_map(static fn (string $prefix): string => \sprintf("LOWER(e.prices) LIKE '%s%%'", $prefix), self::FREE_PRICE_PREFIXES)),
        );
    }

    /**
     * The published events of a member's calendar (the events they go to or are interested in), as "e".
     */
    private function createUserCalendarQueryBuilder(User $user): QueryBuilder
    {
        return $this
            ->getEntityManager()
            ->createQueryBuilder()
            ->from(UserEvent::class, 'ue')
            ->join('ue.event', 'e')
            ->where('ue.user = :user')
            ->andWhere($this->inCalendar('ue'))
            ->andWhere('e.draft = false')
            ->setParameter('user', $user->getId());
    }

    /**
     * A "J'y vais" taken back keeps its row, neither going nor interested (EventParticipationManager::participate()):
     * out of the calendar.
     */
    private function inCalendar(string $alias): string
    {
        return \sprintf('(%1$s.going = true OR %1$s.wish = true)', $alias);
    }

    public function findAllNextEvents(User $user, bool $isNext = true): QueryBuilder
    {
        return $this
            ->createQueryBuilder('e')
            ->join('e.userEvents', 'cal')
            ->where('cal.user = :user')
            ->andWhere($this->inCalendar('cal'))
            ->andWhere('e.draft = false')
            ->andWhere('e.endDate ' . ($isNext ? '>=' : '<') . ' :start_date')
            ->orderBy('e.endDate', $isNext ? SortDirection::Ascending : SortDirection::Descending)
            ->setParameter('user', $user->getId())
            ->setParameter('start_date', $this->calendar->today()->format('Y-m-d'));
    }

    /**
     * The publisher's events online, to come (the soonest to end first) or over (the latest first): its page lists them.
     */
    public function findPublisherEventsQueryBuilder(Publisher $publisher, bool $upcoming): QueryBuilder
    {
        return $this
            ->createPublisherOnlineQueryBuilder($publisher)
            ->andWhere('e.endDate ' . ($upcoming ? '>=' : '<') . ' :today')
            ->orderBy('e.endDate', $upcoming ? SortDirection::Ascending : SortDirection::Descending)
            ->addOrderBy('e.id', SortDirection::Ascending)
            ->setParameter('today', $this->calendar->today()->format('Y-m-d'));
    }

    /**
     * The events online of a publisher or of a venue that end on $since or later, the soonest to end first: what their
     * calendar and their widget list (App\Feed\EventFeedManager).
     */
    public function createFeedQueryBuilder(Publisher|Place $owner, DateTimeInterface $since): QueryBuilder
    {
        $qb = $owner instanceof Publisher
            ? $this->createPublisherOnlineQueryBuilder($owner)
            : $this
                ->createQueryBuilder('e')
                ->where('e.place = :place')
                ->andWhere('e.duplicateOf IS NULL')
                ->andWhere('e.draft = false')
                ->setParameter('place', $owner->getId());

        return $qb
            ->andWhere('e.endDate >= :since')
            ->orderBy('e.endDate', SortDirection::Ascending)
            ->addOrderBy('e.id', SortDirection::Ascending)
            ->setParameter('since', $since->format('Y-m-d'));
    }

    /**
     * The events of these publishers and venues that went online in ($since, $until] and are still to come, online,
     * not folded into another one's page: what their followers hear of (App\Follow\FollowAlertSender). One query per
     * kind, each on its own index.
     *
     * @param list<int> $publisherIds
     * @param list<int> $placeIds
     *
     * @return list<Event> the soonest first
     */
    public function findPublishedForFollowers(array $publisherIds, array $placeIds, DateTimeImmutable $since, DateTimeImmutable $until): array
    {
        $events = [];
        foreach (['publisher' => $publisherIds, 'place' => $placeIds] as $field => $ids) {
            if ([] === $ids) {
                continue;
            }

            /** @var list<Event> $found */
            $found = $this
                ->createQueryBuilder('e')
                ->where(\sprintf('e.%s IN (:ids)', $field))
                ->andWhere('e.publishedAt > :since')
                ->andWhere('e.publishedAt <= :until')
                ->andWhere('e.endDate >= :today')
                ->andWhere('e.draft = false')
                ->andWhere('e.duplicateOf IS NULL')
                ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
                ->setParameter('since', $since)
                ->setParameter('until', $until)
                ->setParameter('today', $until->format('Y-m-d'))
                ->getQuery()
                ->getResult();
            foreach ($found as $event) {
                $events[$event->getId()] = $event;
            }
        }

        $events = array_values($events);
        usort($events, static fn (Event $a, Event $b): int => [$a->getStartDate(), $a->getId()] <=> [$b->getStartDate(), $b->getId()]);

        return $events;
    }

    /**
     * @return int the number of published events of a member's calendar: the ones their profile lists
     */
    public function getUserFavoriteEventsCount(User $user): int
    {
        return (int) $this->createUserCalendarQueryBuilder($user)
            ->select('COUNT(ue.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findAllSimilarsQueryBuilder(Event $event): QueryBuilder
    {
        $qb = $this
            ->createQueryBuilder('e')
            ->where('e.startDate = :from')
            ->andWhere('e.id != :id')
            ->andWhere('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->setParameter('from', $event->getStartDate()->format('Y-m-d'))
            ->setParameter('id', $event->getId())
            ->orderBy('e.name', SortDirection::Ascending);

        if (null !== $event->getPlace()->getCity()) {
            $qb
                ->join('e.place', 'p')
                ->andWhere('p.city = :city')
                ->setParameter('city', $event->getPlace()->getCity()->getId());
        } elseif (null !== $event->getPlace()->getCountry()) {
            $qb
                ->join('e.place', 'p')
                ->andWhere('p.country = :country')
                ->setParameter('country', $event->getPlace()->getCountry()->getId());
        }

        return $qb;
    }

    public function findAllNextQueryBuilder(Event $event): QueryBuilder
    {
        $from = $this->clock->now();

        return $this
            ->createQueryBuilder('e')
            ->where('e.endDate >= :end_date AND e.id != :id AND e.place = :place AND e.duplicateOf IS NULL AND e.draft = false')
            ->orderBy('e.endDate', SortDirection::Ascending)
            ->setParameter('end_date', $from->format('Y-m-d'))
            ->setParameter('id', $event->getId())
            ->setParameter('place', $event->getPlace()->getId());
    }

    public function findTopEventsQueryBuilder(Location $location): QueryBuilder
    {
        $from = $this->calendar->today();
        $to = $from->modify('sunday this week');

        $qb = $this
            ->createQueryBuilder('e')
            ->where('e.endDate BETWEEN :from AND :to')
            ->andWhere('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->orderBy('e.endDate', SortDirection::Ascending)
            ->addOrderBy('e.participations', SortDirection::Descending);

        if ($location->isCity()) {
            $qb
                ->join('e.place', 'p')
                ->join('p.city', 'c')
                ->andWhere('c.id = :city')
                ->setParameter('city', $location->getCity()->getId());
        } elseif ($location->isCountry()) {
            $qb
                ->join('e.place', 'p')
                ->andWhere('p.country = :country')
                ->setParameter('country', $location->getCountry()->getId());
        }

        return $qb
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'));
    }

    public function findUpcomingEvents(Location $location): QueryBuilder
    {
        $from = $this->clock->now();

        $qb = $this
            ->createQueryBuilder('e')
            ->where('e.endDate >= :from')
            ->andWhere('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->setParameter('from', $from->format('Y-m-d'))
            ->orderBy('e.endDate', SortDirection::Ascending)
            ->addOrderBy('e.participations', SortDirection::Descending);

        $this->buildLocationParameters($qb, $location);

        return $qb;
    }

    private function buildLocationParameters(QueryBuilder $queryBuilder, Location $location): void
    {
        if ($location->isCountry()) {
            $queryBuilder
                ->join('e.place', 'p')
                ->andWhere('p.country = :country')
                ->setParameter('country', $location->getCountry()->getId());
        } elseif ($location->isCity()) {
            $queryBuilder
                ->join('e.place', 'p')
                ->andWhere('p.city = :city')
                ->setParameter('city', $location->getCity()->getId());
        }
    }

    /**
     * The categories of the events to come in a city, the most frequent first: the shortcuts of the search panel.
     *
     * @return list<array{0: Tag, events: int|string}> each category, and its number of events to come
     */
    public function findUpcomingCategoriesOfCity(City $city, int $limit): array
    {
        return $this->findUpcomingCategories(new Location()->setCity($city), $limit);
    }

    /**
     * The source categories of the events to come in a city or a country, the most frequent first, as last counted by
     * UpcomingEventCounter. The tags mapped to a category are left out: their pages lead to the category's.
     *
     * @return list<array{0: Tag, events: int|string}> each category, and its number of events to come
     */
    public function findUpcomingCategories(Location $location, int $limit): array
    {
        $qb = $this
            ->getEntityManager()
            ->createQueryBuilder()
            ->select('t', 'uc.events AS events')
            ->from(Tag::class, 't')
            ->join(UpcomingCategory::class, 'uc', Join::ON, 'uc.tag = t')
            ->andWhere('t.category IS NULL')
            ->orderBy('uc.events', SortDirection::Descending)
            ->addOrderBy('t.name', SortDirection::Ascending)
            ->setMaxResults($limit);

        if (null !== $city = $location->getCity()) {
            $qb
                ->andWhere('uc.city = :city')
                ->setParameter('city', $city->getId());
        } elseif (null !== $country = $location->getCountry()) {
            $qb
                ->andWhere('uc.country = :country')
                ->setParameter('country', $country->getId());
        } else {
            // Only cities and countries are counted
            return [];
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * The events of the next seven days that have a picture, the most followed first: the "À l'affiche" cards of the
     * portals.
     *
     * @return Event[]
     */
    public function findHighlights(Location $location, int $limit): array
    {
        $from = $this->calendar->today();

        // The ids first: event_popular_idx covers this query, so MySQL ranks the upcoming events without reading
        // them. Selecting the events themselves would load every upcoming row (~180k) to test its start date, as
        // MySQL pushes no condition down to an index over a virtual column (has_image)
        $qb = $this
            ->createQueryBuilder('e')
            ->select('e.id')
            ->join('e.place', 'p')
            ->andWhere('e.startDate <= :to')
            ->andWhere('e.hasImage = true')
            ->setParameter('to', $from->modify('+6 days')->format('Y-m-d'))
            ->orderBy('e.participations', SortDirection::Descending)
            ->addOrderBy('e.endDate', SortDirection::Ascending)
            ->addOrderBy('e.id', SortDirection::Ascending)
            ->setMaxResults($limit);

        /** @var list<int> $ids */
        $ids = $this
            ->whereUpcoming($qb, $location)
            ->getQuery()
            ->enableResultCache(self::PORTAL_CACHE_TTL)
            ->getSingleColumnResult();

        if ([] === $ids) {
            return [];
        }

        /** @var Event[] $events */
        $events = $this
            ->createQueryBuilder('e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->enableResultCache(self::PORTAL_CACHE_TTL)
            ->getResult();

        $ranks = array_flip($ids);
        usort($events, static fn (Event $a, Event $b): int => $ranks[$a->getId()] <=> $ranks[$b->getId()]);

        $this->loadAllEager($events, ['view' => 'events:portal:list']);

        return $events;
    }

    /**
     * The best of the events a search found: those with a picture first, then the most followed, then in the order of
     * the search. Drafts and duplicates are left out, as the index may lag behind, and so are the events whose status
     * says they may not take place as listed (cancelled, postponed, rescheduled, moved online): only those without a
     * status, or sold out, are put forward.
     *
     * @param list<int> $ids the events found, in the order of the search
     *
     * @return list<Event>
     */
    public function findMostFollowedAmong(array $ids, int $limit): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<array{id: int|string, hasImage: bool|int|string, participations: int|string|null}> $rows */
        $rows = $this
            ->createQueryBuilder('e')
            ->select('e.id, e.hasImage, e.participations')
            ->where('e.id IN (:ids)')
            ->andWhere('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->andWhere('e.status IS NULL OR e.status = :soldOut')
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
            ->setParameter('soldOut', EventStatus::SoldOut->value)
            ->getQuery()
            ->getScalarResult();

        $ranks = array_flip($ids);
        usort($rows, static fn (array $a, array $b): int => [(bool) $b['hasImage'], (int) $b['participations'], $ranks[(int) $a['id']]]
            <=> [(bool) $a['hasImage'], (int) $a['participations'], $ranks[(int) $b['id']]]);
        $best = array_map(static fn (array $row): int => (int) $row['id'], \array_slice($rows, 0, $limit));
        if ([] === $best) {
            return [];
        }

        /** @var Event[] $events */
        $events = $this
            ->createQueryBuilder('e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $best, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getResult();

        $order = array_flip($best);
        usort($events, static fn (Event $a, Event $b): int => $order[$a->getId()] <=> $order[$b->getId()]);
        $this->loadAllEager($events, ['view' => 'events:agenda:list']);

        return $events;
    }

    /**
     * The events whose followers are still to hear of a change made before a time (Event::$flaggedForAlertAt). Strictly
     * before: the column keeps whole seconds, so a change made in the second the run started waits for the next run.
     *
     * Walked by id, from the last event of the previous page: the flags a run clears take events out of the query, and
     * those it keeps are passed over, not read again.
     *
     * @return CursorPagination<array{id: int}>
     */
    public function findFlaggedForAlert(DateTimeImmutable $before, int $batchSize): CursorPagination
    {
        $queryBuilder = $this
            ->createQueryBuilder('e')
            ->select('e.id')
            ->where('e.flaggedForAlertAt < :before')
            ->setParameter('before', $before);

        return new CursorPagination(
            $queryBuilder,
            new OrderConfigurations(new OrderConfiguration('e.id', static fn (array $event): int => $event['id'])),
            $batchSize,
            fetchJoinCollection: false,
        );
    }

    /**
     * Clears the flag of the events whose followers heard of their change (OutingChangeNotifier), unless it moved past
     * the start of the run that read them: a change made meanwhile is told by the next run.
     *
     * @param list<int> $ids
     */
    public function clearAlertFlags(array $ids, DateTimeImmutable $before): void
    {
        if ([] === $ids) {
            return;
        }

        $this
            ->createQueryBuilder('e')
            ->update()
            ->set('e.flaggedForAlertAt', 'NULL')
            ->where('e.id IN (:ids)')
            ->andWhere('e.flaggedForAlertAt < :before')
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();
    }

    /**
     * The cities of a country with the most events to come.
     *
     * @return list<array{0: City, events: int|string}> each city, and its number of events to come
     */
    public function findUpcomingCitiesOfCountry(Country $country, int $limit): array
    {
        return $this
            ->createUpcomingCitiesQueryBuilder($limit)
            ->andWhere('c.country = :country')
            ->setParameter('country', $country->getId())
            ->getQuery()
            ->getResult();
    }

    /**
     * The countries with events to come, as their cards list them on the home and country pages: the featured ones
     * first, then as ranked in the back office, then the busiest; each with its busiest cities.
     *
     * @return list<array{0: Country, events: int|string, cities: list<City>}> each country, its number of events to come, and its busiest cities
     */
    public function findUpcomingCountries(int $cities, ?Country $except = null): array
    {
        $qb = $this
            ->getEntityManager()
            ->createQueryBuilder()
            ->select('c', 'c.upcomingEvents AS events')
            ->addSelect('CASE WHEN c.displayOrder IS NULL THEN 1 ELSE 0 END AS HIDDEN unranked')
            ->from(Country::class, 'c')
            ->where('c.upcomingEvents > 0')
            ->orderBy('c.featured', SortDirection::Descending)
            ->addOrderBy('unranked', SortDirection::Ascending)
            ->addOrderBy('c.displayOrder', SortDirection::Ascending)
            ->addOrderBy('c.upcomingEvents', SortDirection::Descending)
            ->addOrderBy('c.displayName', SortDirection::Ascending);

        if (null !== $except) {
            $qb
                ->andWhere('c.id <> :except')
                ->setParameter('except', $except->getId());
        }

        /** @var list<array{0: Country, events: int|string}> $countries */
        $countries = $qb->getQuery()->getResult();

        return array_map(fn (array $row): array => $row + [
            'cities' => array_column($this->findUpcomingCitiesOfCountry($row[0], $cities), 0),
        ], $countries);
    }

    /**
     * The cities around a city (about 100 km) with the most events to come, the city itself left out.
     *
     * @return list<array{0: City, events: int|string}> each city, and its number of events to come
     */
    public function findUpcomingCitiesAround(City $city, int $limit): array
    {
        // A bounding box rather than a distance: it reads the city coordinates as they are, and the ranking
        // is by events, not by distance
        $latitude = (float) $city->getLatitude();
        $longitude = (float) $city->getLongitude();
        $latitudeDelta = 0.9;
        $longitudeDelta = $latitudeDelta / max(0.2, cos(deg2rad($latitude)));

        return $this
            ->createUpcomingCitiesQueryBuilder($limit)
            ->andWhere('c.id <> :city')
            ->andWhere('c.latitude BETWEEN :minLatitude AND :maxLatitude')
            ->andWhere('c.longitude BETWEEN :minLongitude AND :maxLongitude')
            ->setParameter('city', $city->getId())
            ->setParameter('minLatitude', $latitude - $latitudeDelta)
            ->setParameter('maxLatitude', $latitude + $latitudeDelta)
            ->setParameter('minLongitude', $longitude - $longitudeDelta)
            ->setParameter('maxLongitude', $longitude + $longitudeDelta)
            ->getQuery()
            ->getResult();
    }

    /**
     * The cities next to a city (about 30 km) with events to come, the closest first, the city itself and $excluded
     * left out: the small towns around, which findUpcomingCitiesAround() never lists, the bigger cities always
     * busier. Without them, a town page was only linked from its own events (Ahrefs: orphan pages).
     *
     * admin_zone_type_latitude_idx bounds the latitude and tests the longitude and the events to come before any row
     * is read: ~6k index entries, ~80 rows, 2.5 ms. MySQL is told to (IndexHintWalker): left to itself, it reads every
     * city (~88k) from the type index, ~200 ms on each city page, which it believes cheaper (prod, 2026-11).
     *
     * @param list<int> $excluded the ids of cities already listed
     *
     * @return list<array{0: City, events: int|string}> each city, and its number of events to come
     */
    public function findUpcomingCitiesNearest(City $city, int $limit, array $excluded = []): array
    {
        $latitude = (float) $city->getLatitude();
        $longitude = (float) $city->getLongitude();
        $latitudeDelta = 0.3;
        // A degree of longitude shrinks with the latitude: the squared distance weighs it by cos²
        $cos = max(0.2, cos(deg2rad($latitude)));
        $longitudeDelta = $latitudeDelta / $cos;

        $query = $this
            ->getEntityManager()
            ->createQueryBuilder()
            ->select('c', 'c.upcomingEvents AS events')
            ->addSelect('(c.latitude - :latitude) * (c.latitude - :latitude) + (c.longitude - :longitude) * (c.longitude - :longitude) * :cos2 AS HIDDEN distance')
            ->from(City::class, 'c')
            ->where('c.upcomingEvents > 0')
            ->andWhere('c.id NOT IN (:excluded)')
            ->andWhere('c.latitude BETWEEN :minLatitude AND :maxLatitude')
            ->andWhere('c.longitude BETWEEN :minLongitude AND :maxLongitude')
            ->setParameter('excluded', [$city->getId(), ...$excluded], ArrayParameterType::INTEGER)
            ->setParameter('latitude', $latitude)
            ->setParameter('longitude', $longitude)
            ->setParameter('cos2', $cos * $cos)
            ->setParameter('minLatitude', $latitude - $latitudeDelta)
            ->setParameter('maxLatitude', $latitude + $latitudeDelta)
            ->setParameter('minLongitude', $longitude - $longitudeDelta)
            ->setParameter('maxLongitude', $longitude + $longitudeDelta)
            ->orderBy('distance', SortDirection::Ascending)
            ->addOrderBy('c.id', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery();

        return IndexHintWalker::useIndex($query, 'c', 'admin_zone_type_latitude_idx')
            ->enableResultCache(self::PORTAL_CACHE_TTL)
            ->getResult();
    }

    /**
     * The events to come, and the cities and venues that host them: the key figures of the home page.
     *
     * @return array{events: int, cities: int, places: int}
     */
    public function getUpcomingTotals(): array
    {
        $places = $this
            ->getEntityManager()
            ->createQueryBuilder()
            ->select('COALESCE(SUM(p.upcomingEvents), 0) AS events', 'COUNT(p.id) AS places')
            ->from(Place::class, 'p')
            ->where('p.upcomingEvents > 0')
            ->getQuery()
            ->getSingleResult();

        $cities = $this
            ->getEntityManager()
            ->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(City::class, 'c')
            ->where('c.upcomingEvents > 0')
            ->getQuery()
            ->getSingleScalarResult();

        return ['events' => (int) $places['events'], 'cities' => (int) $cities, 'places' => (int) $places['places']];
    }

    /**
     * The published events to come of each venue that has some: what UpcomingEventCounter stores on places.
     *
     * @param list<int>|null $placeIds the venues to count, null for all of them
     *
     * @return array<int, int> number of events to come, by place id
     */
    public function countUpcomingByPlace(?array $placeIds = null): array
    {
        // The place is not joined: event_upcoming_idx holds its id, so the index alone answers (70 ms instead of 300)
        $qb = $this
            ->createQueryBuilder('e')
            ->select('IDENTITY(e.place) AS place', 'COUNT(e.id) AS events')
            ->andWhere('e.place IS NOT NULL')
            ->groupBy('e.place');

        if (null !== $placeIds) {
            $qb
                ->andWhere('e.place IN (:places)')
                ->setParameter('places', $placeIds);
        }

        $rows = $this->whereUpcoming($qb)->getQuery()->getScalarResult();

        return array_map(intval(...), array_column($rows, 'events', 'place'));
    }

    /**
     * The events of these ids whose category is the nightly pass's to set (EventCategorizer): the imported ones, and the
     * members' that have none (a member's keeps what it has). With each, the category its tags are mapped to, as
     * EventCategoryResolver::resolve() finds it: the source category's tag's, else the one most of its themes are
     * mapped to, the first in the enum's order between equals. And what its words are guessed from, when none is.
     *
     * @return list<array{id: int, stored: string|null, tags: string|null, name: string|null, type: string|null, venue: string|null, source: string|null}>
     */
    public function findCategoryCandidates(int $afterId, int $upToId, bool $upcomingOnly): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $event = $connection->quoteSingleIdentifier('event');
        $order = implode(' ', array_map(static fn (Category $category, int $i): string => \sprintf("WHEN '%s' THEN %d", $category->value, $i), Category::cases(), array_keys(Category::cases())));

        $sql = \sprintf(
            'SELECT e.id, e.category_slug AS current_category, COALESCE('
            . 's.category, '
            . '(SELECT t.category FROM event_tag et INNER JOIN tag t ON t.id = et.tag_id WHERE et.event_id = e.id AND t.category IS NOT NULL GROUP BY t.category ORDER BY COUNT(*) DESC, CASE t.category %2$s END LIMIT 1)'
            . ') AS tags, e.name, e.type, COALESCE(p.name, e.place_name) AS venue, s.name AS source'
            . ' FROM %1$s e LEFT JOIN tag s ON s.id = e.category_id LEFT JOIN place p ON p.id = e.place_id'
            . ' WHERE e.id > :after AND e.id <= :upTo AND (e.from_data IS NOT NULL OR e.category_slug IS NULL)%3$s',
            $event,
            $order,
            $upcomingOnly ? ' AND e.end_date >= :today' : '',
        );
        $parameters = ['after' => $afterId, 'upTo' => $upToId];
        if ($upcomingOnly) {
            $parameters['today'] = $this->calendar->today()->format('Y-m-d');
        }

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'stored' => null === $row['current_category'] ? null : (string) $row['current_category'],
            'tags' => null === $row['tags'] ? null : (string) $row['tags'],
            'name' => null === $row['name'] ? null : (string) $row['name'],
            'type' => null === $row['type'] ? null : (string) $row['type'],
            'venue' => null === $row['venue'] ? null : (string) $row['venue'],
            'source' => null === $row['source'] ? null : (string) $row['source'],
        ], $connection->fetchAllAssociative($sql, $parameters));
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, list<string>> the names of the themes of these events, by id (the events without any left out)
     */
    public function findThemeNamesOf(array $ids): array
    {
        $names = [];
        foreach (array_chunk($ids, 10_000) as $chunk) {
            $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT et.event_id, t.name FROM event_tag et INNER JOIN tag t ON t.id = et.tag_id WHERE et.event_id IN (:ids)',
                ['ids' => $chunk],
                ['ids' => ArrayParameterType::INTEGER],
            );
            foreach ($rows as $row) {
                $names[(int) $row['event_id']][] = (string) $row['name'];
            }
        }

        return $names;
    }

    /**
     * Sets these events' category by SQL: no listener, no re-index (EventCategorizer asks for it).
     *
     * @param list<int> $ids
     */
    public function setCategory(array $ids, ?Category $category): void
    {
        $connection = $this->getEntityManager()->getConnection();
        foreach (array_chunk($ids, 10_000) as $chunk) {
            $connection->executeStatement(
                \sprintf('UPDATE %s SET category_slug = :category WHERE id IN (:ids)', $connection->quoteSingleIdentifier('event')),
                ['category' => $category?->value, 'ids' => $chunk],
                ['ids' => ArrayParameterType::INTEGER],
            );
        }
    }

    /**
     * @return list<int> the events of these ids with a category
     */
    public function findCategorizedIds(int $afterId, int $upToId): array
    {
        return array_map(intval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            \sprintf('SELECT id FROM %s WHERE id > :after AND id <= :upTo AND category_slug IS NOT NULL', $this->getEntityManager()->getConnection()->quoteSingleIdentifier('event')),
            ['after' => $afterId, 'upTo' => $upToId],
        ));
    }

    /**
     * The published events to come of each tag, as category or theme, once each (an event naming the tag both ways
     * counts once): what the back office sorts the tags by (Tag::$upcomingEvents).
     *
     * @return array<int, int> number of events, by tag id (the tags without any left out)
     */
    public function countUpcomingByTag(): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $event = $connection->quoteSingleIdentifier('event');
        $upcoming = 'e.end_date >= :from AND e.duplicate_of_id IS NULL AND e.draft = :draft';
        $rows = $connection->fetchAllAssociative(
            \sprintf('SELECT x.tag_id AS tag, COUNT(DISTINCT x.event_id) AS events FROM (SELECT e.id AS event_id, e.category_id AS tag_id FROM %1$s e WHERE e.category_id IS NOT NULL AND %2$s UNION SELECT et.event_id, et.tag_id FROM event_tag et INNER JOIN %1$s e ON e.id = et.event_id WHERE %2$s) x GROUP BY x.tag_id', $event, $upcoming),
            ['from' => $this->calendar->today()->format('Y-m-d'), 'draft' => false],
            ['draft' => ParameterType::BOOLEAN],
        );

        return array_map(intval(...), array_column($rows, 'events', 'tag'));
    }

    /**
     * Every event of these venues, past, draft or duplicate alike: what a merge of places moves (PlaceMerger).
     *
     * @param list<int> $placeIds
     *
     * @return array<int, int> number of events, by place id (the places without any left out)
     */
    public function countByPlaces(array $placeIds): array
    {
        if ([] === $placeIds) {
            return [];
        }

        $rows = $this
            ->createQueryBuilder('e')
            ->select('IDENTITY(e.place) AS place', 'COUNT(e.id) AS events')
            ->where('e.place IN (:places)')
            ->setParameter('places', $placeIds)
            ->groupBy('e.place')
            ->getQuery()
            ->getScalarResult();

        return array_map(intval(...), array_column($rows, 'events', 'place'));
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, list<string>> the types stored on these events, by id (the events without any left out):
     *                                  what AgendaTypeClassifier compares its findings with
     */
    public function findAgendaTypesOf(array $ids): array
    {
        $types = [];
        foreach (array_chunk($ids, 1_000) as $chunk) {
            $types += $this->agendaTypes($this
                ->createQueryBuilder('e')
                ->where('e.id IN (:ids)')
                ->setParameter('ids', $chunk));
        }

        return $types;
    }

    /**
     * @return array<int, list<string>>
     */
    private function agendaTypes(QueryBuilder $qb): array
    {
        $rows = $qb
            ->select('e.id', 'e.agendaTypes')
            ->andWhere('e.agendaTypes IS NOT NULL')
            ->getQuery()
            ->getScalarResult();

        // A scalar result leaves the column as stored: "concert,famille"
        return array_map(static fn (string $types): array => explode(',', $types), array_column($rows, 'agendaTypes', 'id'));
    }

    /**
     * The published events to come that have a category, counted by the city and the country of their venue: what
     * UpcomingEventCounter stores as UpcomingCategory rows.
     *
     * @param list<int|string>|null $cityIds    with $countryIds, keeps the venues in these cities or in these countries only
     * @param list<int|string>|null $countryIds
     *
     * @return list<array{city: int|string|null, country: string|null, category: int|string, events: int|string}>
     */
    public function countUpcomingCategoriesByZone(?array $cityIds = null, ?array $countryIds = null): array
    {
        $qb = $this
            ->createQueryBuilder('e')
            ->select('IDENTITY(p.city) AS city', 'IDENTITY(p.country) AS country', 'IDENTITY(e.sourceCategory) AS category', 'COUNT(e.id) AS events')
            ->join('e.place', 'p')
            ->andWhere('e.sourceCategory IS NOT NULL')
            ->groupBy('p.city', 'p.country', 'e.sourceCategory');

        if (null !== $cityIds || null !== $countryIds) {
            $qb
                ->andWhere('p.city IN (:cities) OR p.country IN (:countries)')
                ->setParameter('cities', $cityIds ?? [])
                ->setParameter('countries', $countryIds ?? []);
        }

        return $this->whereUpcoming($qb)->getQuery()->getScalarResult();
    }

    /**
     * Cities ("c") with their number of published events to come ("events"), the busiest first.
     *
     * admin_zone_type_upcoming_idx and admin_zone_type_country_upcoming_idx end with this exact order, so MySQL reads
     * them backwards and stops at the limit. With any other order it sorts instead, from the type index (every city):
     * 90 ms instead of 1 ms on a city page.
     */
    private function createUpcomingCitiesQueryBuilder(int $limit): QueryBuilder
    {
        return $this
            ->getEntityManager()
            ->createQueryBuilder()
            ->select('c', 'department', 'c.upcomingEvents AS events')
            ->from(City::class, 'c')
            ->leftJoin('c.parent', 'department')
            ->where('c.upcomingEvents > 0')
            ->orderBy('c.upcomingEvents', SortDirection::Descending)
            ->addOrderBy('c.population', SortDirection::Descending)
            ->setMaxResults($limit);
    }

    /**
     * Keeps the published events ("e") that end today or later, in the location when given ("p" is their venue).
     */
    private function whereUpcoming(QueryBuilder $qb, ?Location $location = null): QueryBuilder
    {
        $qb
            ->andWhere('e.endDate >= :from')
            ->andWhere('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->setParameter('from', $this->calendar->today()->format('Y-m-d'));

        return $this->whereLocation($qb, $location);
    }

    /**
     * Keeps the venues ("p") of the location when given.
     */
    private function whereLocation(QueryBuilder $qb, ?Location $location): QueryBuilder
    {
        if (true === $location?->isCity()) {
            $qb
                ->andWhere('p.city = :location')
                ->setParameter('location', $location->getCity()->getId());
        } elseif (true === $location?->isCountry()) {
            $qb
                ->andWhere('p.country = :location')
                ->setParameter('location', $location->getCountry()->getId());
        }

        return $qb;
    }
}
