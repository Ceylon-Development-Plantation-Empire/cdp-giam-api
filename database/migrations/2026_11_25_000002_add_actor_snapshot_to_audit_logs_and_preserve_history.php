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
     * Adds immutable non-sensitive actor snapshot columns to `audit_logs`,
     * backfills existing records, and detaches `fk_audit_logs_actor` so
     * deleting historical User records preserves `actor_user_id` and snapshot
     * attribution without triggering `prevent_audit_logs_update`.
     */
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('audit_logs', 'actor_username')) {
                $table->string('actor_username', 100)->nullable()->after('actor_user_id');
            }
            if (! Schema::hasColumn('audit_logs', 'actor_name')) {
                $table->string('actor_name', 255)->nullable()->after('actor_username');
            }
            if (! Schema::hasColumn('audit_logs', 'actor_user_type')) {
                $table->string('actor_user_type', 30)->nullable()->after('actor_name');
            }
        });

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS prevent_audit_logs_update');

            // Backfill immutable non-sensitive actor snapshot from users
            DB::statement('
                UPDATE audit_logs al
                INNER JOIN users u ON u.id = al.actor_user_id
                SET al.actor_username = COALESCE(al.actor_username, u.username),
                    al.actor_name = COALESCE(al.actor_name, u.name),
                    al.actor_user_type = COALESCE(al.actor_user_type, u.user_type)
                WHERE al.actor_user_id IS NOT NULL
            ');

            // Drop fk_audit_logs_actor if present so historical actor_user_id is preserved
            $fkExists = DB::select("
                SELECT CONSTRAINT_NAME
                FROM information_schema.TABLE_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'audit_logs'
                  AND CONSTRAINT_NAME = 'fk_audit_logs_actor'
                  AND CONSTRAINT_TYPE = 'FOREIGN KEY'
            ");
            if (! empty($fkExists)) {
                Schema::table('audit_logs', function (Blueprint $table) {
                    $table->dropForeign('fk_audit_logs_actor');
                });
            }

            // Re-enable strict database-level immutability trigger
            DB::unprepared('
                CREATE TRIGGER prevent_audit_logs_update
                BEFORE UPDATE ON audit_logs
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE "45000"
                    SET MESSAGE_TEXT = "AuditLog records are strictly immutable and cannot be updated at the database level.";
                END
            ');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $orphans = DB::select('
                SELECT COUNT(*) AS cnt
                FROM audit_logs al
                LEFT JOIN users u ON u.id = al.actor_user_id
                WHERE al.actor_user_id IS NOT NULL AND u.id IS NULL
            ');
            if (($orphans[0]->cnt ?? 0) === 0) {
                Schema::table('audit_logs', function (Blueprint $table) {
                    $table->foreign('actor_user_id', 'fk_audit_logs_actor')
                        ->references('id')->on('users')
                        ->onDelete('set null');
                });
            }
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['actor_username', 'actor_name', 'actor_user_type'],
                fn ($c) => Schema::hasColumn('audit_logs', $c)
            ));
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
