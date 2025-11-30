<?php

/*
 * This file is part of foskym/flarum-pagination.
 *
 * Copyright (c) 2024 FoskyM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoskyM\Pagination\Console;

use FoskyM\Pagination\Cache\DiscussionCountCache;
use Flarum\Discussion\Discussion;
use Flarum\Tags\Tag;
use Illuminate\Console\Command;

class RefreshDiscussionCountCommand extends Command
{
    protected $signature = 'pagination:refresh-count 
                            {--clear : Clear all cached counts without refreshing}
                            {--all : Refresh counts for all tags and main list}';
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
        
        $queryParams = ['type' => 'filter', 'filters' => [], 'sort' => []];
        
        // Get the count from before refresh (if exists)
        $oldCount = null;
        $age = $this->countCache->getAge($queryParams);
        if ($this->countCache->exists($queryParams)) {
            $cacheKey = 'foskym-pagination.discussionCount.' . md5(json_encode($queryParams));
            $oldCount = app('cache')->get($cacheKey);
        }

        // Compute the actual count
        $count = $this->countCache->refresh($queryParams, function () {
            return Discussion::query()->count();
        });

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
        $mainParams = ['type' => 'filter', 'filters' => [], 'sort' => []];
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
                    $tagParams = [
                        'type' => 'filter',
                        'filters' => ['tag' => $tag->slug],
                        'sort' => []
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
