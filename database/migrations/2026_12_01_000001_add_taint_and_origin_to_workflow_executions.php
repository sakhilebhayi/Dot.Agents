<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-1 (G-01, G-02): what started a workflow, and what it has been exposed to. `taint` uses the RunTaint bits and is
 * ORed into every step's run, so words that arrived by webhook, event, email or the API stay marked as outside content
 * through the whole workflow. `origin` lets work started by a business event be told apart, so it never raises another
 * event (no trigger loops). Additive with defaults: existing rows read as untainted, manually started work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_executions', function (Blueprint $table) {
            if (! Schema::hasColumn('workflow_executions', 'taint')) {
                $table->unsignedTinyInteger('taint')->default(0);
            }
            if (! Schema::hasColumn('workflow_executions', 'origin')) {
                $table->string('origin', 20)->default('manual');
            }
        });
    }

    public function down(): void
    {
        Schema::table('workflow_executions', function (Blueprint $table) {
            if (Schema::hasColumn('workflow_executions', 'origin')) {
                $table->dropColumn('origin');
            }
            if (Schema::hasColumn('workflow_executions', 'taint')) {
                $table->dropColumn('taint');
            }
        });
    }
};
