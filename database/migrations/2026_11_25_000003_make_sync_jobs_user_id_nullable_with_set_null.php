<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Makes `sync_jobs.user_id` nullable and changes deletion behaviour from
     * `ON DELETE CASCADE` to `ON DELETE SET NULL` so synchronization history
     * is preserved when historical Users are removed.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $fkExists = DB::select("
                SELECT CONSTRAINT_NAME
                FROM information_schema.TABLE_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'sync_jobs'
                  AND CONSTRAINT_NAME = 'fk_sync_jobs_user'
                  AND CONSTRAINT_TYPE = 'FOREIGN KEY'
            ");
            if (! empty($fkExists)) {
                Schema::table('sync_jobs', function (Blueprint $table) {
                    $table->dropForeign('fk_sync_jobs_user');
                });
            }
        }

        Schema::table('sync_jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });

        Schema::table('sync_jobs', function (Blueprint $table) {
            $table->foreign('user_id', 'fk_sync_jobs_user')
                ->references('id')->on('users')
                ->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hasNulls = DB::table('sync_jobs')->whereNull('user_id')->exists();
        if ($hasNulls) {
            return;
        }

        Schema::table('sync_jobs', function (Blueprint $table) {
            $table->dropForeign('fk_sync_jobs_user');
        });

        Schema::table('sync_jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });

        Schema::table('sync_jobs', function (Blueprint $table) {
            $table->foreign('user_id', 'fk_sync_jobs_user')
                ->references('id')->on('users')
                ->onDelete('cascade');
        });
    }
};
