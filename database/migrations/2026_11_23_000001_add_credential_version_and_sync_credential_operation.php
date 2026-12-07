<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Add monotonic credential_version to users table
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'credential_version')) {
                $table->unsignedInteger('credential_version')->default(1)->after('version')
                      ->comment('Monotonic counter incremented on every password change/reset for distributed offline conflict resolution');
            }
        });

        // 2. Expand sync_jobs operation ENUM to include SYNC_CREDENTIAL
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("
                ALTER TABLE sync_jobs 
                MODIFY COLUMN operation ENUM('CREATE_USER', 'UPDATE_USER', 'ASSIGN_ACCESS', 'REVOKE_ACCESS', 'DEACTIVATE_USER', 'SYNC_CREDENTIAL') NOT NULL
            ");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'credential_version')) {
                $table->dropColumn('credential_version');
            }
        });

        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("
                ALTER TABLE sync_jobs 
                MODIFY COLUMN operation ENUM('CREATE_USER', 'UPDATE_USER', 'ASSIGN_ACCESS', 'REVOKE_ACCESS', 'DEACTIVATE_USER') NOT NULL
            ");
        }
    }
};
