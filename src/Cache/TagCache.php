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

class TagCache
{
    protected $cache;
    protected $settings;
    protected $cachePrefix = 'foskym-pagination.tags';
    
    public function __construct(CacheRepository $cache, SettingsRepositoryInterface $settings)
    {
        $this->cache = $cache;
        $this->settings = $settings;
    }
    
    /**
     * Generate cache key based on request parameters
     *
     * @param array $params Request parameters (include, filter, etc.)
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
     * Get cached tag data or fetch it if cache is expired
     *
     * @param array $requestParams Request parameters for cache key generation
     * @param callable $fetchCallback Function to fetch tag data if cache is expired
     * @return array
     */
    public function get(array $requestParams, callable $fetchCallback): array
    {
        $ttl = (int) $this->settings->get('foskym-pagination.tagCacheTTL', 600); // Default 10 minutes
        
        // Check if cache is disabled (TTL = 0)
        if ($ttl === 0) {
            return $fetchCallback();
        }
        
        $cacheKey = $this->generateCacheKey($requestParams);
        $cacheTimeKey = $cacheKey . '.time';
        
        $cachedData = $this->cache->get($cacheKey);
        $cachedTime = $this->cache->get($cacheTimeKey);
        
        // Check if cache exists and is not expired
        if ($cachedData !== null && $cachedTime !== null) {
            $age = time() - $cachedTime;
            if ($age < $ttl) {
                return json_decode($cachedData, true);
            }
        }
        
        // Cache expired or doesn't exist, fetch and store
        return $this->refresh($requestParams, $fetchCallback);
    }
    
    /**
     * Manually refresh the cached tag data
     *
     * @param array $requestParams Request parameters for cache key generation
     * @param callable $fetchCallback Function to fetch tag data
     * @return array
     */
    public function refresh(array $requestParams, callable $fetchCallback): array
    {
        $data = $fetchCallback();
        $this->set($requestParams, $data);
        return $data;
    }
    
    /**
     * Set the cached tag data
     *
     * @param array $requestParams Request parameters for cache key generation
     * @param array $data
     * @return void
     */
    public function set(array $requestParams, array $data): void
    {
        $cacheKey = $this->generateCacheKey($requestParams);
        $cacheTimeKey = $cacheKey . '.time';
        
        $this->cache->forever($cacheKey, json_encode($data));
        $this->cache->forever($cacheTimeKey, time());
    }
    
    /**
     * Clear a specific cached tag data
     *
     * @param array $requestParams Request parameters for cache key generation
     * @return void
     */
    public function clear(array $requestParams = []): void
    {
        if (empty($requestParams)) {
            // Clear all caches with this prefix
            $this->clearAll();
        } else {
            $cacheKey = $this->generateCacheKey($requestParams);
            $cacheTimeKey = $cacheKey . '.time';
            
            $this->cache->forget($cacheKey);
            $this->cache->forget($cacheTimeKey);
        }
    }
    
    /**
     * Clear all cached tag data
     *
     * @return void
     */
    public function clearAll(): void
    {
        // This is a best-effort clear. For production, consider using cache tags if supported.
        // For now, we can only flush the entire cache or manually delete known keys
        $this->cache->flush();
    }
    
    /**
     * Get cache age in seconds for a specific request
     *
     * @param array $requestParams Request parameters for cache key generation
     * @return int|null
     */
    public function getAge(array $requestParams): ?int
    {
        $cacheKey = $this->generateCacheKey($requestParams);
        $cacheTimeKey = $cacheKey . '.time';
        
        $cachedTime = $this->cache->get($cacheTimeKey);
        if ($cachedTime === null) {
            return null;
        }
        return time() - $cachedTime;
    }
    
    /**
     * Check if cache exists for specific request params
     *
     * @param array $requestParams Request parameters for cache key generation
     * @return bool
     */
    public function exists(array $requestParams): bool
    {
        $cacheKey = $this->generateCacheKey($requestParams);
        return $this->cache->has($cacheKey);
    }
}
