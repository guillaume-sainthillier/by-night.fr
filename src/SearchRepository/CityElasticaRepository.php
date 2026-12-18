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
use Elastica\Query\MultiMatch;
use FOS\ElasticaBundle\HybridResult;
use FOS\ElasticaBundle\Repository;
use Pagerfanta\PagerfantaInterface;

final class CityElasticaRepository extends Repository
{
    use HighlightedSearchTrait;

    public function findWithSearch(?string $q): PagerfantaInterface
    {
        return $this->findPaginated($this->createSearchQuery($q ?? ''));
    }

    /**
     * Returns a paginated list of hybrid results with highlights.
     *
     * @return PagerfantaInterface<HybridResult>
     */
    public function findWithHighlightsPaginated(string $query): PagerfantaInterface
    {
        return $this->paginateHighlighted($this->createSearchQuery($query), ['name', 'country.name']);
    }

    private function createSearchQuery(string $q): Query
    {
        $query = Query::create(new MultiMatch()
            ->setFields([
                'postalCodes^10',
                'postalCodes.autocomplete^8',
                'country.name^5',
                'name^5',
                'name.autocomplete^3',
                'parent.name',
            ])
            ->setFuzziness(Fuzzy::FUZZINESS)
            ->setPrefixLength(Fuzzy::PREFIX_LENGTH)
            ->setOperator('AND')
            ->setQuery($q));
        // The hits are loaded from the database by their _id (FOSElastica's transformer): none of the document is read
        $query->setSource(false);
        $query->addSort(['_score' => 'DESC']);
        $query->addSort(['population' => 'DESC']);

        return $query;
    }
}
