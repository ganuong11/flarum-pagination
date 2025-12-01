<?php

/*
 * This file is part of foskym/flarum-pagination.
 *
 * Copyright (c) 2024 FoskyM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */
//# You can add this to a cron job for regular updates
//0 */5 * * * cd /path/to/flarum && php flarum pagination:refresh-count --all
namespace FoskyM\Pagination\Console;

use FoskyM\Pagination\Cache\DiscussionCountCache;
use Flarum\Discussion\Discussion;
use Flarum\Tags\Tag;
use Illuminate\Console\Command;

class RefreshDiscussionCountCommand extends Command
{
    protected $signature = 'pagination:refresh-count 
                            {--clear : Clear all cached counts without refreshing}
                            {--all : Refresh counts for all tags and main list}
                            {--status : Show information about all cached counts}';
    protected $description = 'Manually refresh or clear cached discussion counts';

    protected $countCache;

    public function __construct(DiscussionCountCache $countCache)
    {
        parent::__construct();
        $this->countCache = $countCache;
    }

    public function handle()
    {
        if ($this->option('clear')) {
            $this->clearCache();
            return 0;
        }

        if ($this->option('status')) {
            $this->showStatus();
            return 0;
        }

        if ($this->option('all')) {
            $this->refreshAll();
            return 0;
        }

        // Default: refresh main discussion count (no filters)
        $this->refreshMain();
        return 0;
    }

    protected function clearCache()
    {
        $this->info('Clearing all cached discussion counts...');
        $this->countCache->clearAll();
        $this->info('✓ All caches cleared successfully!');
    }

    protected function refreshMain()
    {
        $this->info('Refreshing main discussion count (no filters)...');
        
        // Build query params that match what Filter.php uses
        $query = Discussion::query();
        $sql = $query->toSql();
        $sql = preg_replace('/\s+limit\s+\d+/i', '', $sql);
        $sql = preg_replace('/\s+offset\s+\d+/i', '', $sql);
        $bindings = $query->getBindings();
        
        $queryParams = [
            'type' => 'filter',
            'sql' => $sql,
            'bindings' => $bindings,
        ];
        
        // Show cache key for debugging
        ksort($queryParams);
        $serialized = json_encode($queryParams);
        $hash = md5($serialized);
        $cacheKey = 'foskym-pagination.discussionCount.' . $hash;
        
        $this->line("<fg=gray>Cache key: {$cacheKey}</>");
        $this->line("<fg=gray>Hash: {$hash}</>");
        
        // Get the count from before refresh (if exists)
        $oldCount = null;
        $age = $this->countCache->getAge($queryParams);
        if ($this->countCache->exists($queryParams)) {
            $oldCount = app('cache')->get($cacheKey);
        }

        // Compute the actual count
        $count = $this->countCache->refresh($queryParams, function () {
            return Discussion::query()->count();
        });

        // Verify cache was written
        $verifyCount = app('cache')->get($cacheKey);
        $this->line("<fg=gray>Verified cache value: {$verifyCount}</>");

        $this->info("✓ Cache refreshed successfully!");
        $this->line("");
        
        if ($oldCount !== null) {
            $this->line("Previous cached count: <fg=yellow>{$oldCount}</>");
            $this->line("Cache age: <fg=yellow>" . $this->formatAge($age) . "</>");
        } else {
            $this->line("Previous cached count: <fg=red>None</>");
        }
        
        $this->line("New cached count: <fg=green>{$count}</>");
    }

    protected function refreshAll()
    {
        $this->info('Refreshing all discussion counts...');
        $this->line("");

        // Refresh main count
        $mainQuery = Discussion::query();
        $mainSql = $mainQuery->toSql();
        $mainSql = preg_replace('/\s+limit\s+\d+/i', '', $mainSql);
        $mainSql = preg_replace('/\s+offset\s+\d+/i', '', $mainSql);
        $mainBindings = $mainQuery->getBindings();
        
        $mainParams = [
            'type' => 'filter',
            'sql' => $mainSql,
            'bindings' => $mainBindings,
        ];
        
        $mainCount = $this->countCache->refresh($mainParams, function () {
            return Discussion::query()->count();
        });
        $this->line("✓ Main list: <fg=green>{$mainCount}</> discussions");

        // Refresh per-tag counts if tags extension is enabled
        if (class_exists(Tag::class)) {
            $tags = Tag::query()->get();
            
            if ($tags->count() > 0) {
                $this->line("");
                $this->info("Refreshing tag-specific counts...");
                
                foreach ($tags as $tag) {
                    $tagQuery = $tag->discussions()->getQuery();
                    $tagSql = $tagQuery->toSql();
                    $tagSql = preg_replace('/\s+limit\s+\d+/i', '', $tagSql);
                    $tagSql = preg_replace('/\s+offset\s+\d+/i', '', $tagSql);
                    $tagBindings = $tagQuery->getBindings();
                    
                    $tagParams = [
                        'type' => 'filter',
                        'sql' => $tagSql,
                        'bindings' => $tagBindings,
                    ];
                    
                    $tagCount = $this->countCache->refresh($tagParams, function () use ($tag) {
                        return $tag->discussions()->count();
                    });
                    
                    $this->line("  ✓ Tag '<fg=cyan>{$tag->name}</>' (<fg=yellow>{$tag->slug}</>): <fg=green>{$tagCount}</> discussions");
                }
            }
        }

        $this->line("");
        $this->info('✓ All caches refreshed successfully!');
    }

    protected function showStatus()
    {
        $this->info('Discussion Count Cache Status');
        $this->line("");

        $cache = app('cache');
        $settings = app('flarum.settings');
        $ttl = (int) $settings->get('foskym-pagination.countCacheTTL', 300);

        // Display configuration
        $this->line("<fg=cyan>Configuration:</>");
        $this->line("  TTL: <fg=yellow>" . ($ttl === 0 ? 'Disabled' : "{$ttl} seconds") . "</>");
        $this->line("");

        if ($ttl === 0) {
            $this->warn('⚠ Caching is disabled (TTL = 0). Counts are computed on every request.');
            return;
        }

        // Get all cache keys with the pagination prefix
        $prefix = 'foskym-pagination.discussionCount.';
        $cacheKeys = $this->getCacheKeys($prefix);

        if (empty($cacheKeys)) {
            $this->warn('No cached counts found.');
            $this->line("");
            $this->line("Run '<fg=green>php flarum pagination:refresh-count</>' or '<fg=green>php flarum pagination:refresh-count --all</>' to populate caches.");
            return;
        }

        // Filter out .time keys for display count
        $countKeys = array_filter($cacheKeys, function($key) {
            return strpos($key, '.time') === false;
        });
        
        $this->line("<fg=cyan>Cached Counts:</> (<fg=yellow>" . count($countKeys) . "</> entries)");
        $this->line("");

        $now = time();
        $totalCacheSize = 0;
        
        // Build a map of cache keys to descriptions
        $keyDescriptions = $this->buildCacheKeyDescriptions($prefix);

        foreach ($cacheKeys as $cacheKey) {
            if (strpos($cacheKey, '.time') !== false) {
                continue; // Skip time keys, we'll process them with their count keys
            }

            $count = $cache->get($cacheKey);
            $timeKey = $cacheKey . '.time';
            $cachedTime = $cache->get($timeKey);

            if ($count === null) {
                continue;
            }

            $hash = str_replace($prefix, '', $cacheKey);
            $age = $cachedTime ? ($now - $cachedTime) : null;
            $remainingTTL = $cachedTime ? max(0, $ttl - $age) : 0;
            $isExpired = $age && $age >= $ttl;

            $status = $isExpired ? '<fg=red>Expired</>' : '<fg=green>Active</>';
            $ageStr = $this->formatAge($age);
            $remainingStr = $this->formatAge($remainingTTL);

            // Show description if available
            $description = $keyDescriptions[$cacheKey] ?? 'Unknown query';
            $this->line("  <fg=cyan>{$description}</>");
            $this->line("    Hash: <fg=yellow>{$hash}</>");
            $this->line("    Count: <fg=cyan>{$count}</> discussions");
            $this->line("    Status: {$status}");
            $this->line("    Age: {$ageStr}");
            
            if (!$isExpired) {
                $this->line("    Remaining: {$remainingStr}");
            }
            
            $this->line("");
            $totalCacheSize++;
        }

        $this->line("<fg=cyan>Summary:</>");
        $this->line("  Total cache entries: <fg=yellow>{$totalCacheSize}</>");
        $this->line("  Cache TTL: <fg=yellow>{$ttl}</> seconds");
        $this->line("");
        $this->line("<fg=gray>Tip: Use --clear to remove all caches or --all to refresh all caches</>");
    }

    protected function getCacheKeys(string $prefix): array
    {
        $cache = app('cache');
        $store = $cache->getStore();
        $keys = [];

        // Try to get keys based on cache driver
        if (method_exists($store, 'getMemcached')) {
            // Memcached
            $memcached = $store->getMemcached();
            $allKeys = $memcached->getAllKeys();
            foreach ($allKeys as $key) {
                if (strpos($key, $prefix) === 0 || strpos($key, $prefix) !== false) {
                    $keys[] = $key;
                }
            }
        } elseif (method_exists($store, 'getRedis')) {
            // Redis
            $redis = $store->getRedis();
            $connection = $redis->connection();
            $rawKeys = $connection->keys($prefix . '*');
            
            // Redis may return keys with cache prefix, need to handle both cases
            foreach ($rawKeys as $rawKey) {
                // Remove Laravel cache prefix if exists
                if (is_string($rawKey)) {
                    $keys[] = $rawKey;
                }
            }
            
            $this->line("<fg=gray>Found " . count(array_filter($keys, function($k) { return strpos($k, '.time') === false; })) . " cache entries in Redis</>");
        } elseif (method_exists($store, 'getDirectory')) {
            // File cache - check for known cache keys
            $directory = $store->getDirectory();
            $this->line("<fg=gray>Scanning file cache directory: {$directory}</>");
            
            // Check main list cache
            $testQuery = Discussion::query();
            $testSql = $testQuery->toSql();
            $testSql = preg_replace('/\s+limit\s+\d+/i', '', $testSql);
            $testSql = preg_replace('/\s+offset\s+\d+/i', '', $testSql);
            $testBindings = $testQuery->getBindings();
            
            $testParams = [
                'type' => 'filter',
                'sql' => $testSql,
                'bindings' => $testBindings,
            ];
            ksort($testParams);
            $testHash = md5(json_encode($testParams));
            $testKey = $prefix . $testHash;
            
            if ($cache->has($testKey)) {
                $keys[] = $testKey;
            }
            if ($cache->has($testKey . '.time')) {
                $keys[] = $testKey . '.time';
            }
            
            // Check tag-specific caches if tags extension exists
            if (class_exists(Tag::class)) {
                $tags = Tag::query()->get();
                foreach ($tags as $tag) {
                    $tagQuery = $tag->discussions()->getQuery();
                    $tagSql = $tagQuery->toSql();
                    $tagSql = preg_replace('/\s+limit\s+\d+/i', '', $tagSql);
                    $tagSql = preg_replace('/\s+offset\s+\d+/i', '', $tagSql);
                    $tagBindings = $tagQuery->getBindings();
                    
                    $tagParams = [
                        'type' => 'filter',
                        'sql' => $tagSql,
                        'bindings' => $tagBindings,
                    ];
                    ksort($tagParams);
                    $tagHash = md5(json_encode($tagParams));
                    $tagKey = $prefix . $tagHash;
                    
                    if ($cache->has($tagKey)) {
                        $keys[] = $tagKey;
                    }
                    if ($cache->has($tagKey . '.time')) {
                        $keys[] = $tagKey . '.time';
                    }
                }
            }
            
            $this->line("<fg=gray>Found " . count(array_filter($keys, function($k) { return strpos($k, '.time') === false; })) . " cache entries</>");
        } else {
            // Fallback: try to get known keys
            $this->warn('⚠ Unable to list cache keys automatically for this cache driver.');
            $this->line('Cache store type: ' . get_class($store));
        }

        return array_unique($keys);
    }
    
    protected function buildCacheKeyDescriptions(string $prefix): array
    {
        $descriptions = [];
        
        // Main list
        $mainQuery = Discussion::query();
        $mainSql = $mainQuery->toSql();
        $mainSql = preg_replace('/\s+limit\s+\d+/i', '', $mainSql);
        $mainSql = preg_replace('/\s+offset\s+\d+/i', '', $mainSql);
        $mainBindings = $mainQuery->getBindings();
        
        $mainParams = [
            'type' => 'filter',
            'sql' => $mainSql,
            'bindings' => $mainBindings,
        ];
        ksort($mainParams);
        $mainHash = md5(json_encode($mainParams));
        $mainKey = $prefix . $mainHash;
        $descriptions[$mainKey] = 'Main Discussion List';
        
        // Tag-specific
        if (class_exists(Tag::class)) {
            $tags = Tag::query()->get();
            foreach ($tags as $tag) {
                $tagQuery = $tag->discussions()->getQuery();
                $tagSql = $tagQuery->toSql();
                $tagSql = preg_replace('/\s+limit\s+\d+/i', '', $tagSql);
                $tagSql = preg_replace('/\s+offset\s+\d+/i', '', $tagSql);
                $tagBindings = $tagQuery->getBindings();
                
                $tagParams = [
                    'type' => 'filter',
                    'sql' => $tagSql,
                    'bindings' => $tagBindings,
                ];
                ksort($tagParams);
                $tagHash = md5(json_encode($tagParams));
                $tagKey = $prefix . $tagHash;
                $descriptions[$tagKey] = "Tag: {$tag->name} ({$tag->slug})";
            }
        }
        
        return $descriptions;
    }
    
    protected function formatAge(?int $seconds): string
    {
        if ($seconds === null) {
            return 'N/A';
        }
        
        if ($seconds < 60) {
            return "{$seconds} seconds";
        }
        
        $minutes = floor($seconds / 60);
        if ($minutes < 60) {
            return "{$minutes} minutes";
        }
        
        $hours = floor($minutes / 60);
        $minutes = $minutes % 60;
        
        if ($hours < 24) {
            return "{$hours} hours, {$minutes} minutes";
        }
        
        $days = floor($hours / 24);
        $hours = $hours % 24;
        
        return "{$days} days, {$hours} hours";
    }
}
