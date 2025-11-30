<?php

/*
 * This file is part of foskym/flarum-pagination.
 *
 * Copyright (c) 2024 FoskyM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoskyM\Pagination\Cache;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

class DiscussionCountCache
{
    protected $cache;
    protected $settings;
    protected $cachePrefix = 'foskym-pagination.discussionCount';
    
    public function __construct(CacheRepository $cache, SettingsRepositoryInterface $settings)
    {
        $this->cache = $cache;
        $this->settings = $settings;
    }
    
    /**
     * Generate a unique cache key based on query parameters
     *
     * @param array $params Query parameters (filters, search, sort, etc.)
     * @return string
     */
    protected function generateCacheKey(array $params): string
    {
        // Normalize and sort parameters for consistent cache keys
        ksort($params);
        $serialized = json_encode($params);
        $hash = md5($serialized);
        
        return $this->cachePrefix . '.' . $hash;
    }
    
    /**
     * Get the cached discussion count or compute it if cache is expired
     *
     * @param array $queryParams Query parameters for cache key generation
     * @param callable $computeCallback Function to compute the count if cache is expired
     * @return int
     */
    public function get(array $queryParams, callable $computeCallback): int
    {
        $ttl = (int) $this->settings->get('foskym-pagination.countCacheTTL', 300); // Default 5 minutes
        
        // Check if cache is disabled (TTL = 0)
        if ($ttl === 0) {
            return $computeCallback();
        }
        
        $cacheKey = $this->generateCacheKey($queryParams);
        $cacheTimeKey = $cacheKey . '.time';
        
        $cachedCount = $this->cache->get($cacheKey);
        $cachedTime = $this->cache->get($cacheTimeKey);
        
        // Check if cache exists and is not expired
        if ($cachedCount !== null && $cachedTime !== null) {
            $age = time() - $cachedTime;
            if ($age < $ttl) {
                return (int) $cachedCount;
            }
        }
        
        // Cache expired or doesn't exist, compute and store
        return $this->refresh($queryParams, $computeCallback);
    }
    
    /**
     * Manually refresh the cached discussion count
     *
     * @param array $queryParams Query parameters for cache key generation
     * @param callable $computeCallback Function to compute the count
     * @return int
     */
    public function refresh(array $queryParams, callable $computeCallback): int
    {
        $count = $computeCallback();
        $this->set($queryParams, $count);
        return $count;
    }
    
    /**
     * Set the cached discussion count
     *
     * @param array $queryParams Query parameters for cache key generation
     * @param int $count
     * @return void
     */
    public function set(array $queryParams, int $count): void
    {
        $cacheKey = $this->generateCacheKey($queryParams);
        $cacheTimeKey = $cacheKey . '.time';
        
        $this->cache->forever($cacheKey, $count);
        $this->cache->forever($cacheTimeKey, time());
    }
    
    /**
     * Clear a specific cached discussion count
     *
     * @param array $queryParams Query parameters for cache key generation
     * @return void
     */
    public function clear(array $queryParams = []): void
    {
        if (empty($queryParams)) {
            // Clear all caches with this prefix
            $this->clearAll();
        } else {
            $cacheKey = $this->generateCacheKey($queryParams);
            $cacheTimeKey = $cacheKey . '.time';
            
            $this->cache->forget($cacheKey);
            $this->cache->forget($cacheTimeKey);
        }
    }
    
    /**
     * Clear all cached discussion counts
     *
     * @return void
     */
    public function clearAll(): void
    {
        // Note: This is a best-effort clear. Some cache drivers may not support pattern-based deletion.
        // For production, consider using cache tags if your driver supports them.
        $this->cache->flush();
    }
    
    /**
     * Get cache age in seconds for a specific query
     *
     * @param array $queryParams Query parameters for cache key generation
     * @return int|null
     */
    public function getAge(array $queryParams): ?int
    {
        $cacheKey = $this->generateCacheKey($queryParams);
        $cacheTimeKey = $cacheKey . '.time';
        
        $cachedTime = $this->cache->get($cacheTimeKey);
        if ($cachedTime === null) {
            return null;
        }
        return time() - $cachedTime;
    }
    
    /**
     * Check if cache exists for specific query params
     *
     * @param array $queryParams Query parameters for cache key generation
     * @return bool
     */
    public function exists(array $queryParams): bool
    {
        $cacheKey = $this->generateCacheKey($queryParams);
        return $this->cache->has($cacheKey);
    }
}
