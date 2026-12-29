<?php

namespace App\Services\Runs;

use App\Models\AgentRun;
use App\Models\AgentRunStep;
use App\Support\TakeTurns;
use Illuminate\Database\UniqueConstraintViolationException;

/** Appends to a run's journal. Steps are written once and never changed. */
class Journal
{
    private const ATTEMPTS = 3;

    /**
     * The next number is read and written while holding the run, so everybody who writes in its journal gets a number of their own. Should one
     * still be taken, the unique (run, sequence) index catches it and the write is tried again.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function write(AgentRun $run, string $kind, string $title, array $attributes = []): AgentRunStep
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return TakeTurns::on($run, fn () => AgentRunStep::create([
                    'organization_id' => $run->organization_id,
                    'agent_run_id' => $run->id,
                    'sequence' => (int) AgentRunStep::where('agent_run_id', $run->id)->max('sequence') + 1,
                    'kind' => $kind,
                    'title' => mb_substr($title, 0, 200),
                    ...$attributes,
                ]));
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }
}
