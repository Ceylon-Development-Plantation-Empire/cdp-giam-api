<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Vector-style staff/admin user classification:
     * Make employee_code nullable so admin users (who are not linked to employees) can be created,
     * while preserving referential integrity (RESTRICT) and uniqueness for staff users.
     */
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            Schema::table('users', function (Blueprint $table) {
                $table->dropForeign('fk_users_employee_code');
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('employee_code', 50)->nullable()->change();
        });

        if ($driver === 'mysql') {
            Schema::table('users', function (Blueprint $table) {
                $table->foreign('employee_code', 'fk_users_employee_code')
                    ->references('employee_code')
                    ->on('employees')
                    ->onDelete('restrict')
                    ->onUpdate('restrict');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            Schema::table('users', function (Blueprint $table) {
                $table->dropForeign('fk_users_employee_code');
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('employee_code', 50)->nullable(false)->change();
        });

        if ($driver === 'mysql') {
            Schema::table('users', function (Blueprint $table) {
                $table->foreign('employee_code', 'fk_users_employee_code')
                    ->references('employee_code')
                    ->on('employees')
                    ->onDelete('restrict')
                    ->onUpdate('restrict');
            });
        }
    }
};
