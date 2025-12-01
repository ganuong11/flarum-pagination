<?php

/*
 * This file is part of foskym/flarum-pagination.
 *
 * Copyright (c) 2024 FoskyM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

//crontab -e
# Add: */10 * * * * cd /path/to/flarum && php flarum pagination:refresh-tags
namespace FoskyM\Pagination\Console;

use FoskyM\Pagination\Cache\TagCache;
use Flarum\Tags\Tag;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

class RefreshTagCacheCommand extends Command
{
    protected $signature = 'pagination:refresh-tags 
                            {--clear : Clear all cached tag data without refreshing}
                            {--status : Show information about all cached tag data}';
    protected $description = 'Manually refresh or clear cached tag data';

    protected $tagCache;
    protected $cache;

    public function __construct(TagCache $tagCache, CacheRepository $cache)
    {
        parent::__construct();
        $this->tagCache = $tagCache;
        $this->cache = $cache;
    }

    public function handle()
    {
        // Check if tags extension is enabled
        if (!class_exists(Tag::class)) {
            $this->error('Tags extension is not installed or enabled.');
            return 1;
        }

        if ($this->option('clear')) {
            $this->clearCache();
            return 0;
        }

        if ($this->option('status')) {
            $this->showStatus();
            return 0;
        }

        // Default: refresh tags cache
        $this->refreshTags();
        return 0;
    }

    protected function clearCache()
    {
        $this->info('Clearing all cached tag data...');
        $this->tagCache->clearAll();
        $this->info('✓ All tag caches cleared successfully!');
    }

    protected function refreshTags()
    {
        $this->info('Refreshing tag cache...');
        
        // Simulate typical tag request parameters
        $requestParams = [
            'include' => 'children,lastPostedDiscussion,parent',
            'filter' => [],
            'sort' => '',
        ];
        
        // Show cache key for debugging
        ksort($requestParams);
        $serialized = json_encode($requestParams);
        $hash = md5($serialized);
        $cacheKey = 'foskym-pagination.tags.' . $hash;
        
        $this->line("<fg=gray>Cache key: {$cacheKey}</>");
        $this->line("<fg=gray>Hash: {$hash}</>");
        
        // Get old cache info if exists
        $oldAge = $this->tagCache->getAge($requestParams);
        
        // Fetch fresh tag data
        $tags = Tag::query()->with(['parent', 'children', 'lastPostedDiscussion'])->get();
        
        // Build the API-like response structure
        $data = [
            'data' => $tags->map(function ($tag) {
                return [
                    'type' => 'tags',
                    'id' => (string) $tag->id,
                    'attributes' => [
                        'name' => $tag->name,
                        'description' => $tag->description,
                        'slug' => $tag->slug,
                        'color' => $tag->color,
                        'backgroundUrl' => $tag->background_url,
                        'backgroundMode' => $tag->background_mode,
                        'icon' => $tag->icon,
                        'discussionCount' => $tag->discussion_count,
                        'position' => $tag->position,
                        'defaultSort' => $tag->default_sort,
                        'isChild' => $tag->parent_id !== null,
                        'isHidden' => $tag->is_hidden,
                        'lastPostedAt' => $tag->last_posted_at?->toIso8601String(),
                        'canStartDiscussion' => false, // Would need actor context
                        'canAddToDiscussion' => false, // Would need actor context
                    ],
                    'relationships' => [
                        'children' => [
                            'data' => $tag->children->map(fn($child) => [
                                'type' => 'tags',
                                'id' => (string) $child->id
                            ])->toArray()
                        ],
                        'lastPostedDiscussion' => $tag->last_posted_discussion_id ? [
                            'data' => [
                                'type' => 'discussions',
                                'id' => (string) $tag->last_posted_discussion_id
                            ]
                        ] : ['data' => null],
                        'parent' => $tag->parent_id ? [
                            'data' => [
                                'type' => 'tags',
                                'id' => (string) $tag->parent_id
                            ]
                        ] : null,
                    ]
                ];
            })->toArray()
        ];
        
        // Store in cache
        $this->tagCache->set($requestParams, $data);
        
        // Verify cache was written
        $verifyExists = $this->cache->has($cacheKey);
        $this->line("<fg=gray>Cache written: " . ($verifyExists ? 'Yes' : 'No') . "</>");

        $this->info("✓ Tag cache refreshed successfully!");
        $this->line("");
        
        if ($oldAge !== null) {
            $this->line("Previous cache age: <fg=yellow>" . $this->formatAge($oldAge) . "</>");
        } else {
            $this->line("Previous cache: <fg=red>None</>");
        }
        
        $this->line("Total tags cached: <fg=green>" . $tags->count() . "</>");
        $this->line("Cache key: <fg=cyan>{$cacheKey}</>");
    }

    protected function showStatus()
    {
        $this->info('Tag Cache Status');
        $this->line("");

        $settings = app('flarum.settings');
        $ttl = (int) $settings->get('foskym-pagination.tagCacheTTL', 600);

        // Display configuration
        $this->line("<fg=cyan>Configuration:</>");
        $this->line("  TTL: <fg=yellow>" . ($ttl === 0 ? 'Disabled' : "{$ttl} seconds") . "</>");
        $this->line("");

        if ($ttl === 0) {
            $this->warn('⚠ Tag caching is disabled (TTL = 0). Tags are fetched on every request.');
            return;
        }

        // Get all cache keys with the tag prefix
        $prefix = 'foskym-pagination.tags.';
        $cacheKeys = $this->getCacheKeys($prefix);

        if (empty($cacheKeys)) {
            $this->warn('No cached tag data found.');
            $this->line("");
            $this->line("Run '<fg=green>php flarum pagination:refresh-tags</>' to populate cache.");
            return;
        }

        // Filter out .time keys for display count
        $countKeys = array_filter($cacheKeys, function($key) {
            return strpos($key, '.time') === false;
        });
        
        $this->line("<fg=cyan>Cached Tag Data:</> (<fg=yellow>" . count($countKeys) . "</> entries)");
        $this->line("");

        $now = time();

        foreach ($cacheKeys as $cacheKey) {
            if (strpos($cacheKey, '.time') !== false) {
                continue; // Skip time keys
            }

            $data = $this->cache->get($cacheKey);
            $timeKey = $cacheKey . '.time';
            $cachedTime = $this->cache->get($timeKey);

            if ($data === null) {
                continue;
            }

            $decodedData = json_decode($data, true);
            $tagCount = isset($decodedData['data']) ? count($decodedData['data']) : 0;
            
            // Extract tag names from cached data
            $tagNames = [];
            if (isset($decodedData['data']) && is_array($decodedData['data'])) {
                foreach ($decodedData['data'] as $tagData) {
                    if (isset($tagData['attributes']['name'])) {
                        $tagNames[] = $tagData['attributes']['name'];
                    }
                }
            }

            $hash = str_replace($prefix, '', $cacheKey);
            $age = $cachedTime ? ($now - $cachedTime) : null;
            $remainingTTL = $cachedTime ? max(0, $ttl - $age) : 0;
            $isExpired = $age && $age >= $ttl;

            $status = $isExpired ? '<fg=red>Expired</>' : '<fg=green>Active</>';
            $ageStr = $this->formatAge($age);
            $remainingStr = $this->formatAge($remainingTTL);

            $this->line("  <fg=cyan>Tags API Response</>");
            $this->line("    Hash: <fg=yellow>{$hash}</>");
            $this->line("    Total tags: <fg=cyan>{$tagCount}</>");
            
            // Display tag names
            if (!empty($tagNames)) {
                $this->line("    Tags: <fg=green>" . implode('</>, <fg=green>', $tagNames) . "</>");
            }
            
            $this->line("    Status: {$status}");
            $this->line("    Age: {$ageStr}");
            
            if (!$isExpired) {
                $this->line("    Remaining: {$remainingStr}");
            }
            
            $this->line("");
        }

        $this->line("<fg=cyan>Summary:</>");
        $this->line("  Total cache entries: <fg=yellow>" . count($countKeys) . "</>");
        $this->line("  Cache TTL: <fg=yellow>{$ttl}</> seconds");
        $this->line("");
        $this->line("<fg=gray>Tip: Use --clear to remove all caches or run without options to refresh</>");
    }

    protected function getCacheKeys(string $prefix): array
    {
        $cache = $this->cache;
        $store = $cache->getStore();
        $keys = [];

        // Try to get keys based on cache driver
        if (method_exists($store, 'getMemcached')) {
            // Memcached
            $memcached = $store->getMemcached();
            $allKeys = $memcached->getAllKeys();
            foreach ($allKeys as $key) {
                if (strpos($key, $prefix) !== false) {
                    $keys[] = $key;
                }
            }
        } elseif (method_exists($store, 'getRedis')) {
            // Redis
            $redis = $store->getRedis();
            $connection = $redis->connection();
            $rawKeys = $connection->keys($prefix . '*');
            
            foreach ($rawKeys as $rawKey) {
                if (is_string($rawKey)) {
                    $keys[] = $rawKey;
                }
            }
            
            $this->line("<fg=gray>Found " . count(array_filter($keys, function($k) { return strpos($k, '.time') === false; })) . " cache entries in Redis</>");
        } elseif (method_exists($store, 'getDirectory')) {
            // File cache
            $directory = $store->getDirectory();
            $this->line("<fg=gray>Scanning file cache directory: {$directory}</>");
            
            // Check for the standard tags cache
            $requestParams = [
                'include' => 'children,lastPostedDiscussion,parent',
                'filter' => [],
                'sort' => '',
            ];
            ksort($requestParams);
            $testHash = md5(json_encode($requestParams));
            $testKey = $prefix . $testHash;
            
            if ($cache->has($testKey)) {
                $keys[] = $testKey;
            }
            if ($cache->has($testKey . '.time')) {
                $keys[] = $testKey . '.time';
            }
            
            $this->line("<fg=gray>Found " . count(array_filter($keys, function($k) { return strpos($k, '.time') === false; })) . " cache entries</>");
        } else {
            $this->warn('⚠ Unable to list cache keys automatically for this cache driver.');
            $this->line('Cache store type: ' . get_class($store));
        }

        return array_unique($keys);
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
