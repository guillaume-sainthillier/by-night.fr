<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\SearchRepository;

use Elastica\Query;
use Elastica\Query\AbstractQuery;
use Elastica\Query\BoolQuery;
use Elastica\Query\MultiMatch;
use FOS\ElasticaBundle\HybridResult;
use FOS\ElasticaBundle\Paginator\FantaPaginatorAdapter;
use FOS\ElasticaBundle\Repository;
use Pagerfanta\Adapter\AdapterInterface;
use Pagerfanta\PagerfantaInterface;

/**
 * Members are found by their username only: it is the one name their public profile shows.
 */
final class UserElasticaRepository extends Repository
{
    use HighlightedSearchTrait;

    public function findWithSearch(?string $q): AdapterInterface
    {
        // Scored: the best matching usernames first, not the index order a filter leaves them in
        return new FantaPaginatorAdapter($this->createPaginatorAdapter($this->createQuery(new BoolQuery()->addMust($this->createMatch($q ?? '')))));
    }

    /**
     * Returns a paginated list of hybrid results with highlights.
     *
     * @return PagerfantaInterface<HybridResult>
     */
    public function findWithHighlightsPaginated(string $query): PagerfantaInterface
    {
        return $this->paginateHighlighted($this->createQuery($this->createMatch($query)), ['username']);
    }

    private function createMatch(string $q): MultiMatch
    {
        return new MultiMatch()
            ->setFields(['username'])
            ->setQuery($q)
            ->setFuzziness(Fuzzy::FUZZINESS)
            ->setPrefixLength(Fuzzy::PREFIX_LENGTH)
            ->setOperator('AND');
    }

    private function createQuery(AbstractQuery $query): Query
    {
        // The hits are loaded from the database by their _id (FOSElastica's transformer): none of the document is read
        return Query::create($query)->setSource(false);
    }
}
