<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds REACTIVATE_USER to sync_jobs.operation. When a disabled user is enabled again,
 * GIAM calls the project's status endpoint with is_active/can_login = true
 * (a profile UPDATE_USER does not change the active flag in projects such as Centrix).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE sync_jobs
                MODIFY COLUMN operation ENUM('CREATE_USER', 'UPDATE_USER', 'ASSIGN_ACCESS', 'REVOKE_ACCESS', 'DEACTIVATE_USER', 'SYNC_CREDENTIAL', 'REACTIVATE_USER') NOT NULL
            ");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            // DEACTIVATE_USER uses the same status endpoint and payload shape, so existing
            // REACTIVATE_USER rows keep working after the rollback.
            DB::table('sync_jobs')->where('operation', 'REACTIVATE_USER')->update(['operation' => 'DEACTIVATE_USER']);

            DB::statement("
                ALTER TABLE sync_jobs
                MODIFY COLUMN operation ENUM('CREATE_USER', 'UPDATE_USER', 'ASSIGN_ACCESS', 'REVOKE_ACCESS', 'DEACTIVATE_USER', 'SYNC_CREDENTIAL') NOT NULL
            ");
        }
    }
};
