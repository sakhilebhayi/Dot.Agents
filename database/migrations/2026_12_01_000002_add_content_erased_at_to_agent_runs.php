<?php

use App\Support\ReferenceIndexes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a run's content (what was asked, said and done) was erased, by a person's erasure request or by retention. The
 * run's figures stay; only the words go. Retention reads this so it never erases the same run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->timestamp('content_erased_at')->nullable();
            $table->index(['status', 'finished_at']);
        });
    }

    public function down(): void
    {
        ReferenceIndexes::keptFor(['agent_runs'], function (): void {
            Schema::table('agent_runs', function (Blueprint $table) {
                $table->dropIndex(['status', 'finished_at']);
                $table->dropColumn('content_erased_at');
            });
        });
    }
};
