<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\SearchRepository;

use App\Entity\City;
use Elastica\Query;
use Elastica\Query\AbstractQuery;
use Elastica\Query\BoolQuery;
use Elastica\Query\ConstantScore;
use Elastica\Query\DisMax;
use Elastica\Query\Exists;
use Elastica\Query\FunctionScore;
use Elastica\Query\MatchQuery;
use Elastica\Query\MultiMatch;
use FOS\ElasticaBundle\HybridResult;
use FOS\ElasticaBundle\Paginator\FantaPaginatorAdapter;
use FOS\ElasticaBundle\Repository;
use Pagerfanta\Adapter\AdapterInterface;
use Pagerfanta\Pagerfanta;
use Pagerfanta\PagerfantaInterface;

/**
 * The venues, found by their name, street, town and postal code (/recherche, the header search): those without events
 * to come too, unlike the events' search, which only lists what is still to come. Every word typed is required, but the
 * French stop words ("Bar à Ongles de Lattes" finds "Le Bar À Ongles By V Lattes"). The venues with events to come and
 * those around the visitor's city come first.
 */
final class PlaceElasticaRepository extends Repository
{
    /**
     * What a venue named exactly as typed gains, after its events to come are counted: more than the words of any other
     * venue weigh (a rare word scores about 150, ×2.5 for a venue with hundreds of events to come), so "Double 6" finds
     * "Double 6" before the busy "Le Double Fond".
     */
    private const float EXACT_NAME_BOOST = 1000.0;

    public function findWithSearch(string $q, ?City $near = null): AdapterInterface
    {
        return new FantaPaginatorAdapter($this->createPaginatorAdapter($this->createSearchQuery($q, $near, asTyped: false)));
    }

    /**
     * The header search: the beginnings of the words too ("bar ongl"), with the words found marked.
     *
     * @return PagerfantaInterface<HybridResult>
     */
    public function findWithHighlightsPaginated(string $q, ?City $near = null): PagerfantaInterface
    {
        $query = $this->createSearchQuery($q, $near, asTyped: true);
        $query->setHighlight([
            'fields' => [
                'name' => [
                    'pre_tags' => ['__aa-highlight__'],
                    'post_tags' => ['__/aa-highlight__'],
                    'number_of_fragments' => 0,
                ],
                'cityName' => [
                    'pre_tags' => ['__aa-highlight__'],
                    'post_tags' => ['__/aa-highlight__'],
                    'number_of_fragments' => 0,
                ],
            ],
        ]);

        return new Pagerfanta(new FantaPaginatorAdapter($this->createHybridPaginatorAdapter($query)));
    }

    private function createSearchQuery(string $q, ?City $near, bool $asTyped): Query
    {
        $query = Query::create($this->favourNear($this->favourExactName($this->favourActive($this->createKeywordsQuery($q, $asTyped)), $q), $near));
        // The hits are loaded from the database by their _id (FOSElastica's transformer): none of the document is read
        $query->setSource(false);
        $query->addSort(['_score' => ['order' => 'desc']]);
        $query->addSort(['upcomingEvents' => ['order' => 'desc']]);

        return $query;
    }

    private function createKeywordsQuery(string $keywords, bool $asTyped): DisMax
    {
        $query = new DisMax()
            ->setTieBreaker(0.3)
            // Each word in one of the fields: the name, then the town ("bar ongles lattes")
            ->addQuery(new MultiMatch()
                ->setType(MultiMatch::TYPE_CROSS_FIELDS)
                ->setQuery($keywords)
                ->setFields(['name^5', 'cityName^2', 'cityPostalCode^2', 'street'])
                ->setAnalyzer('text_search')
                ->setOperator(MultiMatch::OPERATOR_AND)
                ->setParam('boost', 3))
            // A typo in the name, last
            ->addQuery(new MultiMatch()
                ->setQuery($keywords)
                ->setFields(['name'])
                ->setFuzziness(Fuzzy::FUZZINESS)
                ->setPrefixLength(Fuzzy::PREFIX_LENGTH)
                ->setOperator(MultiMatch::OPERATOR_AND)
                ->setParam('boost', 0.1));

        if ($asTyped) {
            // The beginnings of the words: "bar ongl" finds the "Bar À Ongles"
            $query->addQuery(new MultiMatch()
                ->setType(MultiMatch::TYPE_CROSS_FIELDS)
                ->setQuery($keywords)
                ->setFields(['name.autocomplete^5', 'cityName.autocomplete^2'])
                ->setAnalyzer('text_search')
                ->setOperator(MultiMatch::OPERATOR_AND));
        }

        return $query;
    }

    /**
     * The venue whose whole name is what was typed, whatever its case, accents, punctuation and leading article
     * ("le havre" is "Le Havre", "gouville sur mer" is "Gouville-Sur-Mer"): an exact name says which venue is looked
     * for, where the town-named venues and the generic names ("Village", "Bibliothèque Municipale") otherwise came
     * after every venue of the town. Added after the venues with events to come are favoured, which would otherwise
     * scale the bonus of a venue without any down to a third; among namesakes, the words' score still ranks the busiest
     * first.
     */
    private function favourExactName(AbstractQuery $query, string $keywords): BoolQuery
    {
        return new BoolQuery()
            ->addMust($query)
            ->addShould(new ConstantScore(new MatchQuery('name.exact', $keywords))->setBoost(self::EXACT_NAME_BOOST));
    }

    /**
     * A venue with events to come scored higher, more so the more it has (Elasticsearch's log2p, log10(2 + events):
     * ×0.3 without, ×1 with 8, ×2 with 98): every hit names all the words, the one still open comes first.
     */
    private function favourActive(AbstractQuery $query): FunctionScore
    {
        return new FunctionScore()
            ->setQuery($query)
            ->addFieldValueFactorFunction('upcomingEvents', 1.0, FunctionScore::FIELD_VALUE_FACTOR_MODIFIER_LOG2P, 0)
            ->setBoostMode(FunctionScore::BOOST_MODE_MULTIPLY);
    }

    /**
     * The venues of a city and around it scored up to three times as high, as the events of the search
     * (EventElasticaRepository::favourNear()). A venue without a city (a country only) is not around: Elasticsearch
     * scores a missing location as the closest.
     */
    private function favourNear(AbstractQuery $query, ?City $city): AbstractQuery
    {
        if (null === $city?->getLatitude() || null === $city->getLongitude()) {
            return $query;
        }

        return new FunctionScore()
            ->setQuery($query)
            ->addWeightFunction(1.0)
            ->addDecayFunction(FunctionScore::DECAY_GAUSS, 'city.location', \sprintf('%F,%F', $city->getLatitude(), $city->getLongitude()), '30km', '10km', 0.5, 2.0, new Exists('city.location'))
            ->setScoreMode(FunctionScore::SCORE_MODE_SUM)
            ->setBoostMode(FunctionScore::BOOST_MODE_MULTIPLY);
    }
}
