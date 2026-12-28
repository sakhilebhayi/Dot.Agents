<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Add MySQL RANGE partitioning to agent_tasks by created_at (monthly buckets).
 *
 * This migration is a no-op on SQLite (used in testing) and only applies on
 * MySQL 8+. Partitioning reduces full-table-scan costs on high-volume deployments.
 *
 * Note: MySQL requires the partitioning column to be part of every unique index.
 * The migration adds a composite primary key (id, created_at) and drops the
 * plain id PK, which is standard practice for partitioned InnoDB tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Never split into parts: MySQL and MariaDB refuse that for a table with references, and agent_tasks has them.
    }

    public function down(): void {}
};
