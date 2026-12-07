<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // b. org_provinces.country_code -> org_countries.code
        Schema::table('org_provinces', function (Blueprint $table) {
            $table->index('country_code', 'org_provinces_country_idx');
            $table->foreign('country_code', 'fk_provinces_country')
                ->references('code')->on('org_countries')
                ->onUpdate('cascade')
                ->onDelete('restrict');
        });

        // c. Remove orphan user_sessions rows and add nullable FK -> users.id
        DB::statement('DELETE FROM user_sessions WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM users)');
        Schema::table('user_sessions', function (Blueprint $table) {
            $table->foreign('user_id', 'fk_user_sessions_user')
                ->references('id')->on('users')
                ->onDelete('cascade');
        });

        // d. Enforce 1-to-1 on users.employee_id (multiple NULLs allowed in MySQL UNIQUE)
        Schema::table('users', function (Blueprint $table) {
            $table->unique('employee_id', 'users_employee_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign('fk_users_employee_id');
            $table->dropUnique('users_employee_id_unique');
            $table->foreign('employee_id', 'fk_users_employee_id')
                ->references('id')->on('employees')
                ->onUpdate('cascade')
                ->onDelete('set null');
        });

        Schema::table('user_sessions', function (Blueprint $table) {
            $table->dropForeign('fk_user_sessions_user');
        });

        Schema::table('org_provinces', function (Blueprint $table) {
            $table->dropForeign('fk_provinces_country');
            $table->dropIndex('org_provinces_country_idx');
        });
    }
};
