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
    protected $cacheKey = 'foskym-pagination.totalDiscussionCount';
    protected $cacheTimeKey = 'foskym-pagination.totalDiscussionCount.time';
    
    public function __construct(CacheRepository $cache, SettingsRepositoryInterface $settings)
    {
        $this->cache = $cache;
        $this->settings = $settings;
    }
    
    /**
     * Get the cached discussion count or compute it if cache is expired
     *
     * @param callable $computeCallback Function to compute the count if cache is expired
     * @return int
     */
    public function get(callable $computeCallback): int
    {
        $ttl = (int) $this->settings->get('foskym-pagination.countCacheTTL', 300); // Default 5 minutes
        
        // Check if cache is disabled (TTL = 0)
        if ($ttl === 0) {
            return $computeCallback();
        }
        
        $cachedCount = $this->cache->get($this->cacheKey);
        $cachedTime = $this->cache->get($this->cacheTimeKey);
        
        // Check if cache exists and is not expired
        if ($cachedCount !== null && $cachedTime !== null) {
            $age = time() - $cachedTime;
            if ($age < $ttl) {
                return (int) $cachedCount;
            }
        }
        
        // Cache expired or doesn't exist, compute and store
        return $this->refresh($computeCallback);
    }
    
    /**
     * Manually refresh the cached discussion count
     *
     * @param callable $computeCallback Function to compute the count
     * @return int
     */
    public function refresh(callable $computeCallback): int
    {
        $count = $computeCallback();
        $this->set($count);
        return $count;
    }
    
    /**
     * Set the cached discussion count
     *
     * @param int $count
     * @return void
     */
    public function set(int $count): void
    {
        $this->cache->forever($this->cacheKey, $count);
        $this->cache->forever($this->cacheTimeKey, time());
    }
    
    /**
     * Clear the cached discussion count
     *
     * @return void
     */
    public function clear(): void
    {
        $this->cache->forget($this->cacheKey);
        $this->cache->forget($this->cacheTimeKey);
    }
    
    /**
     * Get cache age in seconds
     *
     * @return int|null
     */
    public function getAge(): ?int
    {
        $cachedTime = $this->cache->get($this->cacheTimeKey);
        if ($cachedTime === null) {
            return null;
        }
        return time() - $cachedTime;
    }
    
    /**
     * Check if cache exists
     *
     * @return bool
     */
    public function exists(): bool
    {
        return $this->cache->has($this->cacheKey);
    }
}
