<?php

namespace App\Services\Runs;

use App\Models\AgentRun;
use App\Models\AgentTask;

/**
 * How often one agent has failed in the last hour: the one counter behind the immune-system check
 * (HandleAgentTaskFailed) and the "keeps failing" email (RunAlerts). Test runs never count.
 */
class FailureCount
{
    public const REPEATED = 3;

    public function lastHour(int $deploymentId): int
    {
        $runs = AgentRun::withoutGlobalScope('organization')
            ->where('agent_deployment_id', $deploymentId)
            ->whereIn('status', [AgentRun::FAILED, AgentRun::STOPPED])
            ->where('is_test', false)
            ->where('updated_at', '>=', now()->subHour())
            ->count();

        $tasks = AgentTask::withoutGlobalScope('organization')
            ->where('agent_deployment_id', $deploymentId)
            ->where('status', 'failed')
            ->where('created_at', '>=', now()->subHour())
            ->count();

        return max($runs, $tasks);
    }

    public function isRepeated(int $deploymentId): bool
    {
        return $this->lastHour($deploymentId) >= self::REPEATED;
    }
}
