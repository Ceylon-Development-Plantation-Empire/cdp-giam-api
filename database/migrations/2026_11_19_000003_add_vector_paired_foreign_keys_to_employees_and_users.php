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
        // 1. Employees table
        Schema::table('employees', function (Blueprint $table) {
            if (! Schema::hasColumn('employees', 'country_id')) {
                $table->unsignedInteger('country_id')->nullable()->after('country');
            }
            if (! Schema::hasColumn('employees', 'province_id')) {
                $table->unsignedInteger('province_id')->nullable()->after('province_code');
            }
            if (! Schema::hasColumn('employees', 'zonal_id')) {
                $table->unsignedInteger('zonal_id')->nullable()->after('zonal_code');
            }
            if (! Schema::hasColumn('employees', 'region_id')) {
                $table->unsignedInteger('region_id')->nullable()->after('region_code');
            }
            if (! Schema::hasColumn('employees', 'branch_id')) {
                $table->unsignedInteger('branch_id')->nullable()->after('branch_code');
            }
            if (! Schema::hasColumn('employees', 'department_id')) {
                $table->unsignedInteger('department_id')->nullable()->after('department_code');
            }
            if (! Schema::hasColumn('employees', 'designation_id')) {
                $table->unsignedInteger('designation_id')->nullable()->after('designation_code');
            }
            if (! Schema::hasColumn('employees', 'reporting_manager_id')) {
                $table->unsignedBigInteger('reporting_manager_id')->nullable()->after('reporting_manager_code');
            }
            if (! Schema::hasColumn('employees', 'joined_at')) {
                $table->date('joined_at')->nullable()->after('start_date');
            }
        });

        // Make optional columns nullable in MySQL for seamless Vector bulk import ingestion
        DB::statement('ALTER TABLE employees MODIFY COLUMN address_line_1 VARCHAR(255) NULL');
        DB::statement('ALTER TABLE employees MODIFY COLUMN city VARCHAR(100) NULL');
        DB::statement('ALTER TABLE employees MODIFY COLUMN country VARCHAR(100) NULL DEFAULT "Sri Lanka"');
        DB::statement('ALTER TABLE employees MODIFY COLUMN start_date DATE NULL');
        DB::statement('ALTER TABLE employees MODIFY COLUMN province_code VARCHAR(50) NULL');
        DB::statement('ALTER TABLE employees MODIFY COLUMN zonal_code VARCHAR(50) NULL');
        DB::statement('ALTER TABLE employees MODIFY COLUMN region_code VARCHAR(50) NULL');
        DB::statement('ALTER TABLE employees MODIFY COLUMN department_code VARCHAR(50) NULL');
        DB::statement('ALTER TABLE employees MODIFY COLUMN designation_code VARCHAR(50) NULL');

        // 2. Users table
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'employee_id')) {
                $table->unsignedBigInteger('employee_id')->nullable()->after('employee_code');
                $table->foreign('employee_id', 'fk_users_employee_id')
                      ->references('id')->on('employees')
                      ->onUpdate('cascade')
                      ->onDelete('set null');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'employee_id')) {
                $table->dropForeign('fk_users_employee_id');
                $table->dropColumn('employee_id');
            }
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn([
                'country_id', 'province_id', 'zonal_id', 'region_id',
                'branch_id', 'department_id', 'designation_id',
                'reporting_manager_id', 'joined_at',
            ]);
        });
    }
};
