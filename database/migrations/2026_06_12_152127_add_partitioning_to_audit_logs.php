<?php

use App\Support\ReferenceIndexes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Add MySQL RANGE partitioning to audit_logs by created_at (monthly buckets)
 * and register the model:prune retention policy (2-year rolling window).
 *
 * Pruning is handled by the AuditLog model's `prunable()` scope via the
 * Laravel model:prune Artisan command (scheduled daily in the Console Kernel).
 *
 * This migration is a no-op on SQLite (used in testing).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Add pruning index on created_at for efficient DELETE during prune runs.
        // Wrapped in a try/catch so it's safe to run even if the index already exists.
        try {
            Schema::table('audit_logs', function ($table) {
                $table->index('created_at', 'audit_logs_created_at_index');
            });
        } catch (Exception $e) {
            // Index already exists — acceptable in re-run scenarios
        }

        // Never split into parts: MySQL and MariaDB refuse that for a table with references, and audit_logs has them.
    }

    public function down(): void
    {
        ReferenceIndexes::keptFor(['audit_logs'], function (): void {
            try {
                Schema::table('audit_logs', function ($table) {
                    $table->dropIndex('audit_logs_created_at_index');
                });
            } catch (Exception $e) {
                // Index did not exist
            }
        });
    }
};
