<?php

namespace Tests\Feature;

use App\Models\AgentScorecard;
use App\Models\AgentTask;
use App\Models\UsageRecord;
use App\Models\WorkflowExecution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SmallCostsTest extends TestCase
{
    use RefreshDatabase;

    public function test_what_a_short_call_to_a_model_costs_is_not_rounded_away(): void
    {
        $record = UsageRecord::factory()->create(['total_cost' => 0.000013]);
        UsageRecord::factory()->create(['organization_id' => $record->organization_id, 'total_cost' => 0.000048]);

        $this->assertSame('0.000013', $record->fresh()->total_cost);
        $this->assertEqualsWithDelta(0.000061, (float) UsageRecord::withoutGlobalScopes()->sum('total_cost'), 0.0000001);
    }

    public function test_every_cost_that_runs_are_added_up_into_keeps_six_decimals(): void
    {
        foreach ([[UsageRecord::class, 'total_cost'], [AgentTask::class, 'cost'], [WorkflowExecution::class, 'total_cost'], [AgentScorecard::class, 'total_cost']] as [$model, $column]) {
            $this->assertSame('decimal:6', (new $model)->getCasts()[$column], $model);

            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $kept = collect(Schema::getColumns((new $model)->getTable()))->firstWhere('name', $column);
                $this->assertSame(['decimal(12,6)', false], [$kept['type'], $kept['nullable']], $model);
            }
        }
    }
}
