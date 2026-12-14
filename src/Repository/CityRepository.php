<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Repository;

use App\Comparator\CityComparator;
use App\Contracts\DtoFindableRepositoryInterface;
use App\Contracts\MultipleEagerLoaderInterface;
use App\Dto\CityDto;
use App\Entity\City;
use App\Entity\CityLegacySlug;
use App\Entity\Country;
use App\Entity\Event;
use App\Entity\Place;
use App\Enum\Category;
use App\SEO\TagPageIndexingPolicy;
use App\Utils\CityManipulator;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Override;
use Silarhi\CursorPagination\Configuration\OrderConfiguration;
use Silarhi\CursorPagination\Configuration\OrderConfigurations;
use Silarhi\CursorPagination\Pagination\CursorPagination;
use Silarhi\TimeBundle\Calendar\AppCalendar;
use SortDirection;

/**
 * @extends ServiceEntityRepository<City>
 *
 * @implements DtoFindableRepositoryInterface<CityDto, City>
 * @implements MultipleEagerLoaderInterface<City>
 *
 * @method City|null find($id, $lockMode = null, $lockVersion = null)
 * @method City|null findOneBy(array $criteria, array $orderBy = null)
 * @method City[]    findAll()
 * @method City[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
final class CityRepository extends ServiceEntityRepository implements DtoFindableRepositoryInterface, MultipleEagerLoaderInterface
{
    public function __construct(ManagerRegistry $registry, private readonly CityManipulator $cityManipulator, private readonly AppCalendar $calendar)
    {
        parent::__construct($registry, City::class);
    }

    #[Override]
    public function createQueryBuilder($alias, $indexBy = null): QueryBuilder
    {
        return parent::createQueryBuilder($alias, $indexBy)
            ->addSelect('p')
            ->addSelect('country')
            ->leftJoin($alias . '.parent', 'p')
            ->join($alias . '.country', 'country');
    }

    /**
     * The cities with events to come, as last counted by UpcomingEventCounter.
     */
    public function countWithUpcomingEvents(): int
    {
        // Not createQueryBuilder(): its joins are for the city pages
        return (int) $this
            ->getEntityManager()
            ->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(City::class, 'c')
            ->where('c.upcomingEvents > 0')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function loadAllEager(array $entities, array $context = []): void
    {
        $entityIds = array_map(static fn (City $entity): ?int => $entity->getId(), $entities);
        if ([] === $entityIds) {
            return;
        }

        $view = $context['view'] ?? null;

        $loadZipCities = fn () => $this
            ->createQueryBuilder('c')
            ->select('PARTIAL c.{id}')
            ->addSelect('z')
            ->leftJoin('c.zipCities', 'z')
            ->where('c.id IN (:ids)')
            ->setParameter('ids', $entityIds)
            ->getQuery()
            ->getResult();

        if ('elasticsearch:document' === $view) {
            $loadZipCities();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function findAllByDtos(array $dtos, bool $eager): array
    {
        $cityNameWheres = [];
        $postalCodesWheres = [];
        $officialCodesWheres = [];

        foreach ($dtos as $dto) {
            if (
                (null === $dto->name && null === $dto->postalCode)
                || null === $dto->country?->entityId) {
                continue;
            }

            if (null !== $dto->name) {
                $cities = $this->cityManipulator->getCityNameAlternatives($dto->name);
                foreach ($cities as $city) {
                    $cityNameWheres[$dto->country->entityId][$city] = true;
                }
            }

            if (null !== $dto->postalCode) {
                $postalCodesWheres[$dto->country->entityId][$dto->postalCode] = true;
            }

            $officialCode = CityComparator::communeCode($dto->officialCode);
            if (null !== $officialCode) {
                $officialCodesWheres[$dto->country->entityId][$officialCode] = true;
            }
        }

        // One query per criterion: OR-ed together, the name branch and the joined postal code
        // branch kept MySQL off both indexes and every lookup read all the cities of the country.
        $found = [];
        foreach ([$this->findByNames($cityNameWheres), $this->findByPostalCodes($postalCodesWheres), $this->findByOfficialCodes($officialCodesWheres)] as $results) {
            foreach ($results as $city) {
                $found[$city->getId()] = $city;
            }
        }

        return array_values($found);
    }

    /**
     * @param array<string, array<string|int, true>> $cityNameWheres city names by country id
     *
     * @return City[]
     */
    private function findByNames(array $cityNameWheres): array
    {
        if ([] === $cityNameWheres) {
            return [];
        }

        $wheres = [];
        // With its parent: an association to the root of the admin_zone inheritance cannot be
        // proxied, so Doctrine would otherwise load each city's parent with a query of its own
        $queryBuilder = $this->createQueryBuilder('c');

        $i = 1;
        foreach ($cityNameWheres as $countryId => $cityNames) {
            $countryPlaceholder = \sprintf('city_name_country_%d', $i);
            $cityNamesPlaceholder = \sprintf('city_name_names_%d', $i);
            $wheres[] = \sprintf(
                '(c.country = :%s AND c.name IN(:%s))',
                $countryPlaceholder,
                $cityNamesPlaceholder
            );

            $queryBuilder
                ->setParameter($countryPlaceholder, $countryId)
                ->setParameter($cityNamesPlaceholder, array_map(strval(...), array_keys($cityNames)), ArrayParameterType::STRING);
            ++$i;
        }

        return $queryBuilder
            ->where(implode(' OR ', $wheres))
            ->getQuery()
            ->getResult();
    }

    /**
     * @param array<string, array<string|int, true>> $officialCodesWheres the communes' official codes by country id
     *
     * @return City[]
     */
    private function findByOfficialCodes(array $officialCodesWheres): array
    {
        if ([] === $officialCodesWheres) {
            return [];
        }

        $wheres = [];
        $queryBuilder = $this->createQueryBuilder('c');

        $i = 1;
        foreach ($officialCodesWheres as $countryId => $officialCodes) {
            $countryPlaceholder = \sprintf('official_code_country_%d', $i);
            $officialCodesPlaceholder = \sprintf('official_code_codes_%d', $i);
            $wheres[] = \sprintf('(c.country = :%s AND c.officialCode IN(:%s))', $countryPlaceholder, $officialCodesPlaceholder);

            // Array keys turn "31555" into an int, see findByPostalCodes()
            $queryBuilder
                ->setParameter($countryPlaceholder, $countryId)
                ->setParameter($officialCodesPlaceholder, array_map(strval(...), array_keys($officialCodes)), ArrayParameterType::STRING);
            ++$i;
        }

        return $queryBuilder
            ->where(implode(' OR ', $wheres))
            ->getQuery()
            ->getResult();
    }

    /**
     * @param array<string, array<string|int, true>> $postalCodesWheres postal codes by country id
     *
     * @return City[]
     */
    private function findByPostalCodes(array $postalCodesWheres): array
    {
        if ([] === $postalCodesWheres) {
            return [];
        }

        $wheres = [];
        // With its parent, see findByNames()
        $queryBuilder = $this
            ->createQueryBuilder('c')
            ->join('c.zipCities', 'z');

        $i = 1;
        foreach ($postalCodesWheres as $countryId => $postalCodes) {
            $countryPlaceholder = \sprintf('postal_code_country_%d', $i);
            $postalCodesPlaceholder = \sprintf('postal_code_names_%d', $i);
            // Filtered on the zip code's own country too, so the lookup starts from the
            // zip_city (country, postal code) index rather than from the cities
            $wheres[] = \sprintf(
                '(z.country = :%1$s AND z.postalCode IN(:%2$s) AND c.country = :%1$s)',
                $countryPlaceholder,
                $postalCodesPlaceholder
            );

            // Array keys turn "31000" into an int: bound as integers, MySQL would compare
            // postal_code numerically and could not use the zip_city index on it.
            $queryBuilder
                ->setParameter($countryPlaceholder, $countryId)
                ->setParameter($postalCodesPlaceholder, array_map(strval(...), array_keys($postalCodes)), ArrayParameterType::STRING);
            ++$i;
        }

        return $queryBuilder
            ->where(implode(' OR ', $wheres))
            ->getQuery()
            ->getResult();
    }

    /**
     * Cities with at least one published event ending on or after $from, with that event count, the count of events to
     * come UpcomingEventCounter last stored (DatePageIndexingPolicy), and the count of these events per category
     * ("category_concert"…): what its category page lists, the events of its audience included (Famille, Étudiant).
     *
     * @return CursorPagination<array<string, string|int>> slug, nb, upcoming and category_<value>
     */
    public function findAllSitemap(DateTimeInterface $from, int $batchSize): CursorPagination
    {
        $queryBuilder = parent::createQueryBuilder('c')
            // The count UpcomingEventCounter stored, which the date pages are judged on (DatePageIndexingPolicy)
            ->select('c.slug, COUNT(e.id) AS nb, MAX(c.upcomingEvents) AS upcoming')
            ->join(Place::class, 'p', Join::ON, 'p.city = c')
            ->join(Event::class, 'e', Join::ON, 'e.place = p')
            ->where('e.endDate >= :from')
            ->andWhere('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->setParameter('from', $from->format('Y-m-d'))
            ->groupBy('c.slug');

        foreach (Category::cases() as $category) {
            $condition = \sprintf('e.category = :category_%s', $category->value);
            $audience = $category->getAudience();
            if (null !== $audience) {
                // A simple_array column: "family,student", matched whole between commas
                $condition .= \sprintf(" OR CONCAT(',', e.agendaTypes, ',') LIKE :audience_%s", $audience->value);
                $queryBuilder->setParameter('audience_' . $audience->value, '%,' . $audience->value . ',%');
            }

            $queryBuilder
                ->addSelect(\sprintf('SUM(CASE WHEN %s THEN 1 ELSE 0 END) AS category_%s', $condition, $category->value))
                ->setParameter('category_' . $category->value, $category->value);
        }

        return new CursorPagination(
            $queryBuilder,
            new OrderConfigurations(new OrderConfiguration('c.slug', static fn (array $city): string => $city['slug'])),
            $batchSize,
            fetchJoinCollection: false,
        );
    }

    /**
     * The cities with at least $minEvents published events to come, as last counted by UpcomingEventCounter, the
     * busiest first: the agendas /llms.txt lists. admin_zone_type_upcoming_idx ends with this order (the id, as the
     * primary key, closes every InnoDB index), so MySQL reads each page from the index instead of grouping the events
     * to come.
     *
     * Read by pages of 500 with a cursor on (upcoming events, population, id): toIterable() streams the hydration only,
     * the MySQL driver still buffers the whole result set client-side.
     *
     * @return iterable<array{id: int, name: string, slug: string, department: string|null, country: string, events: int, population: int}>
     */
    public function findAllLlmsTxt(int $minEvents): iterable
    {
        $queryBuilder = parent::createQueryBuilder('c')
            ->select('c.id, c.name, c.slug, p.name AS department, co.displayName AS country, c.upcomingEvents AS events, c.population')
            ->leftJoin('c.parent', 'p')
            ->join('c.country', 'co')
            ->where('c.upcomingEvents >= :minEvents')
            ->setParameter('minEvents', $minEvents);

        /** @var CursorPagination<array{id: int, name: string, slug: string, department: string|null, country: string, events: int, population: int}> $pagination */
        $pagination = new CursorPagination(
            $queryBuilder,
            new OrderConfigurations(
                new OrderConfiguration('c.upcomingEvents', static fn (array $city): int => (int) $city['events'], false, false),
                new OrderConfiguration('c.population', static fn (array $city): int => (int) $city['population'], false, false),
                new OrderConfiguration('c.id', static fn (array $city): int => (int) $city['id'], true, true),
            ),
            500,
            // scalar rows: no collection to fetch-join, and no root entity for the paginator's id subquery
            fetchJoinCollection: false,
        );

        return $pagination->getResults();
    }

    /**
     * @return iterable<array{citySlug: string, tagId: int, tagSlug: string}>
     */
    public function findAllTagsSitemap(int $batchSize): iterable
    {
        // A city and a tag make one row of each query: together they are the cursor
        $tagCursor = static fn (string $tagAlias): OrderConfigurations => new OrderConfigurations(
            new OrderConfiguration('c.slug', static fn (array $tag): string => $tag['citySlug']),
            new OrderConfiguration($tagAlias . '.id', static fn (array $tag): int => $tag['tagId']),
        );

        // Tags from category relation
        $categories = parent::createQueryBuilder('c')
            ->select('c.slug AS citySlug, cat.id AS tagId, cat.slug AS tagSlug')
            ->join(Place::class, 'p', Join::ON, 'p.city = c')
            ->join(Event::class, 'e', Join::ON, 'e.place = p')
            ->join('e.sourceCategory', 'cat')
            // A tag mapped to a category leads to the category's page
            ->where('cat.category IS NULL')
            ->andWhere('e.endDate >= :from')
            ->andWhere('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->setParameter('from', $this->calendar->today()->format('Y-m-d'))
            ->groupBy('c.slug, cat.id, cat.slug')
            // The pages listing a few events are not indexed (TagPageIndexingPolicy)
            ->having('COUNT(DISTINCT e.id) >= :minEvents')
            ->setParameter('minEvents', TagPageIndexingPolicy::MIN_EVENTS);

        yield from new CursorPagination($categories, $tagCursor('cat'), $batchSize, fetchJoinCollection: false);

        // Tags from themes relation
        $themes = parent::createQueryBuilder('c')
            ->select('c.slug AS citySlug, t.id AS tagId, t.slug AS tagSlug')
            ->join(Place::class, 'p', Join::ON, 'p.city = c')
            ->join(Event::class, 'e', Join::ON, 'e.place = p')
            ->join('e.themes', 't')
            ->where('t.category IS NULL')
            ->andWhere('e.endDate >= :from')
            ->andWhere('e.duplicateOf IS NULL')
            ->andWhere('e.draft = false')
            ->setParameter('from', $this->calendar->today()->format('Y-m-d'))
            ->groupBy('c.slug, t.id, t.slug')
            ->having('COUNT(DISTINCT e.id) >= :minEvents')
            ->setParameter('minEvents', TagPageIndexingPolicy::MIN_EVENTS);

        yield from new CursorPagination($themes, $tagCursor('t'), $batchSize, fetchJoinCollection: false);
    }

    /**
     * @return string[]
     */
    public function findAllRandomNames(?Country $country = null, int $limit = 5): array
    {
        $qb = parent::createQueryBuilder('c')
            ->select('c.name, c.slug, c2.name AS country')
            ->join('c.country', 'c2');

        if (null !== $country) {
            $qb
                ->where('c2 = :country')
                ->setParameter('country', $country->getId());
        }

        // Rendered in the footer of every page: the 50 biggest cities only change with a GeoNames import
        $results = $qb
            ->orderBy('c.population', SortDirection::Descending)
            ->setMaxResults(50)
            ->getQuery()
            ->enableResultCache(86400) // 1 day
            ->getScalarResult();

        shuffle($results);

        return \array_slice($results, 0, $limit);
    }

    /**
     * The most populated cities of a country: the shortcuts of the search panel before a city is known.
     *
     * @return City[]
     */
    public function findBiggestOfCountry(string $countrySlug, int $limit): array
    {
        // createQueryBuilder() joins the country as "country"
        return $this->createQueryBuilder('c')
            ->where('country.slug = :country')
            ->setParameter('country', $countrySlug)
            // The order of admin_zone_type_population_idx (type, population, then the id every InnoDB index ends
            // with), read backwards: the first cities found are the ones listed, < 1 ms. A tie broken by name sorted
            // the ~59k cities of France first, ~150 ms
            ->orderBy('c.population', SortDirection::Descending)
            ->addOrderBy('c.id', SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The cities flagged as metropolises in the back office, ranked by their display order then population.
     *
     * @return City[]
     */
    public function findMetropolises(int $limit): array
    {
        // createQueryBuilder() joins the parent (the department) as "p" and the country as "country"
        return $this->createQueryBuilder('c')
            ->addSelect('CASE WHEN c.displayOrder IS NULL THEN 1 ELSE 0 END AS HIDDEN unranked')
            ->where('c.metropolis = true')
            ->orderBy('unranked', SortDirection::Ascending)
            ->addOrderBy('c.displayOrder', SortDirection::Ascending)
            ->addOrderBy('c.population', SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            // A flag set in the back office shows within 10 minutes
            ->enableResultCache(600)
            ->getResult();
    }

    /**
     * The city that had this slug, its newest owner first.
     */
    public function findOneByLegacySlug(string $slug): ?City
    {
        return $this->createQueryBuilder('c')
            ->join(CityLegacySlug::class, 'l', Join::ON, 'l.city = c')
            ->where('l.slug = :slug')
            ->orderBy('l.id', SortDirection::Descending)
            ->setParameter('slug', $slug)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneBySlug(string $slug): ?City
    {
        return $this->createQueryBuilder('c')
            ->where('c.slug = :slug')
            ->setParameter('slug', $slug)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
