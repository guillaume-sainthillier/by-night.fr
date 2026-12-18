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
use FOS\ElasticaBundle\HybridResult;
use FOS\ElasticaBundle\Paginator\FantaPaginatorAdapter;
use Pagerfanta\Pagerfanta;
use Pagerfanta\PagerfantaInterface;

/**
 * The header search of a repository (FOS\ElasticaBundle\Repository): its hits with the words found marked in their
 * fields, "__aa-highlight__Bikini__/aa-highlight__", as assets/js/utils/highlight.ts splits them. The whole value is
 * kept: no fragment.
 */
trait HighlightedSearchTrait
{
    /**
     * @param list<string> $fields
     *
     * @return PagerfantaInterface<HybridResult>
     */
    private function paginateHighlighted(Query $query, array $fields): PagerfantaInterface
    {
        $query->setHighlight([
            'fields' => array_fill_keys($fields, [
                'pre_tags' => ['__aa-highlight__'],
                'post_tags' => ['__/aa-highlight__'],
                'number_of_fragments' => 0,
            ]),
        ]);

        return new Pagerfanta(new FantaPaginatorAdapter($this->createHybridPaginatorAdapter($query)));
    }
}
