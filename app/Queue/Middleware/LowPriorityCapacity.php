<?php

namespace App\Queue\Middleware;

use Illuminate\Support\Facades\Cache;

class LowPriorityCapacity
{
    public function handle(object $job, callable $next): void
    {
        for ($slot = 0; $slot < max(1, config('chat.low_priority_concurrency', 2)); $slot++) {
            $lock = Cache::lock('chat-low-priority:'.$slot, 120);
            if (! $lock->get()) {
                continue;
            }
            try {
                $next($job);
            } finally {
                $lock->release();
            }

            return;
        }
        $job->release(random_int(3, 8));
    }
}
