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
use Illuminate\Console\Command;

class RefreshDiscussionCountCommand extends Command
{
    protected $signature = 'pagination:refresh-count';
    protected $description = 'Manually refresh the cached total discussion count';

    protected $countCache;

    public function __construct(DiscussionCountCache $countCache)
    {
        parent::__construct();
        $this->countCache = $countCache;
    }

    public function handle()
    {
        $this->info('Refreshing cached discussion count...');
        
        // Get the count from before refresh (if exists)
        $oldCount = null;
        $age = $this->countCache->getAge();
        if ($this->countCache->exists()) {
            $oldCount = app('cache')->get('foskym-pagination.totalDiscussionCount');
        }

        // Compute the actual count
        $count = $this->countCache->refresh(function () {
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
        
        return 0;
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
