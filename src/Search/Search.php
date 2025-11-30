<?php

/*
 * This file is part of foskym/flarum-pagination.
 *
 * Copyright (c) 2024 FoskyM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoskyM\Pagination\Search;

use Flarum\Search\SearchState;
use Flarum\Query\QueryCriteria;
use FoskyM\Pagination\Cache\DiscussionCountCache;
use Illuminate\Database\Capsule\Manager as DB;

class Search
{
    protected $countCache;

    public function __construct(DiscussionCountCache $countCache)
    {
        $this->countCache = $countCache;
    }

    public function __invoke(SearchState $searchState, QueryCriteria $queryCriteria)
    {
        $count = $this->countCache->get(function () use ($searchState) {
            $query = $searchState->getQuery();
            $query = clone $query;

            $sql = $query->toSql();
            $sql = preg_replace('/\s+limit\s+\d+/i', '', $sql);
            $sql = preg_replace('/\s+offset\s+\d+/i', '', $sql);
            $bindings = $query->getBindings();
            $sql = str_replace('?', "'%s'", $sql);
            $sql = vsprintf($sql, $bindings);

            $query = DB::table(DB::raw("($sql) as t"));

            return $query->count();
        });

        $_REQUEST['totalResultsCount'] = $count;
    }
}