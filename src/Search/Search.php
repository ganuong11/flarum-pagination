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
        // Get the actual query to generate a unique cache key based on the SQL
        $query = $searchState->getQuery();
        $clonedQuery = clone $query;
        
        // Get SQL without limit/offset for cache key
        $sql = $clonedQuery->toSql();
        $sql = preg_replace('/\s+limit\s+\d+/i', '', $sql);
        $sql = preg_replace('/\s+offset\s+\d+/i', '', $sql);
        $bindings = $clonedQuery->getBindings();
        
        // Create unique cache key based on the actual SQL query
        $queryParams = [
            'type' => 'search',
            'sql' => $sql,
            'bindings' => $bindings,
        ];

        $count = $this->countCache->get($queryParams, function () use ($sql, $bindings) {
            $boundSql = str_replace('?', "'%s'", $sql);
            $boundSql = vsprintf($boundSql, $bindings);
            
            $countQuery = DB::table(DB::raw("($boundSql) as t"));
            return $countQuery->count();
        });

        $_REQUEST['totalResultsCount'] = $count;
    }
}