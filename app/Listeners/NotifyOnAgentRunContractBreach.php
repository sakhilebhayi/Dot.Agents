<?php

namespace App\Listeners;

use App\Events\AgentRunContractBreach;
use App\Services\Runs\RunAlerts;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Tells the agent's owner and deployer that a run went past its contract (at most once an hour per agent). */
class NotifyOnAgentRunContractBreach implements ShouldQueue
{
    public string $queue = 'notifications';

    /** Queued only after the transaction that fired the event commits. */
    public bool $afterCommit = true;

    public function __construct(private readonly RunAlerts $alerts) {}

    public function handle(AgentRunContractBreach $event): void
    {
        $this->alerts->contractBreach($event->deployment, $event->boundType, $event->measuredValue, $event->limitValue);
    }
}
