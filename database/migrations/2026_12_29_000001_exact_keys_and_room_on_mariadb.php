<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SQLite tells "abc" from "ABC" and stores text of any length. MariaDB does neither unless asked: a caller's second key would be taken for the
 * first and its work left undone, and a long text would be refused. A short call to a model costs less than a hundredth of a cent, which SQLite
 * keeps and four decimals would round to nothing, so costs keep six, as the runs they are added up from do.
 */
return new class extends Migration
{
    private const EXACT = ['agent_runs' => 'idempotency_key', 'agent_effects' => 'idempotency_key', 'workflow_executions' => 'idempotency_key', 'business_templates' => 'name'];

    private const COSTS = ['usage_records' => 'total_cost', 'agent_tasks' => 'cost', 'workflow_executions' => 'total_cost', 'agent_scorecards' => 'total_cost'];

    public function up(): void
    {
        // Every database but SQLite rounds to the decimals a column has.
        if (DB::getDriverName() !== 'sqlite') {
            foreach (self::COSTS as $table => $column) {
                Schema::table($table, fn (Blueprint $t) => $t->decimal($column, 12, 6)->default(0)->change());
            }
        }

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::EXACT as $table => $column) {
            $is = collect(Schema::getColumns($table))->firstWhere('name', $column);
            DB::statement("alter table `{$table}` modify `{$column}` {$is['type']} character set utf8mb4 collate utf8mb4_bin ".($is['nullable'] ? 'null' : 'not null'));
        }

        Schema::table('agent_tasks', fn (Blueprint $table) => $table->mediumText('description')->change());
        Schema::table('agent_test_cases', fn (Blueprint $table) => $table->mediumText('input')->change());
    }

    public function down(): void
    {
        // Exact keys and room do no harm, and taking them back could refuse rows that are there.
    }
};
