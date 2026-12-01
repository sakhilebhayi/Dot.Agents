<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Proves the agent-steps worker (`queue:work agents --queue=agent-steps`) is draining, not just the main one: it goes
 * onto the same connection and queue as RunAgentStep, so only that worker can refresh the timestamp /up/scheduler reads.
 */
class AgentStepsHeartbeat implements ShouldQueue
{
    use Queueable;

    public const KEY = 'dot.agent_steps_heartbeat';

    public function __construct()
    {
        $this->onConnection(config('agents.queue_connection'))->onQueue(config('agents.queue'));
    }

    public function handle(): void
    {
        Cache::forever(self::KEY, now()->toIso8601String());
    }
}
