<?php

namespace App\Jobs;

use App\Services\Runs\RunSweeper;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Stuck-run recovery that does not depend on the scheduled `agents:sweep-runs`, which is paused while the host runs
 * essential cron only. QueueHeartbeat (always kept) offers it every five minutes; the cache gate lets one through per
 * window, and the sweeper itself is bounded and leaves leased or fresh runs alone.
 */
class SweepStuckRuns implements ShouldQueue
{
    use Queueable;

    public const GATE = 'dot.sweep_stuck_runs';

    public const EVERY_SECONDS = 290;

    public int $tries = 1;

    public int $timeout = 60;

    /** Dispatches at most once per window, however often it is asked. */
    public static function offer(): bool
    {
        if (! Cache::add(self::GATE, now()->toIso8601String(), self::EVERY_SECONDS)) {
            return false;
        }

        self::dispatch();

        return true;
    }

    public function handle(RunSweeper $sweeper): void
    {
        TenantContext::system(fn () => $sweeper->sweep());
    }
}
