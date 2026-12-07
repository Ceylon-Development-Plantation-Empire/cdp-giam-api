<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE employees MODIFY COLUMN employee_type ENUM('permanent', 'non_permanent', 'full_time', 'part_time', 'intern', 'contract', 'probation', 'solo') NOT NULL DEFAULT 'permanent'");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE employees MODIFY COLUMN employee_type ENUM('permanent', 'contract', 'probation', 'intern', 'part_time') NOT NULL DEFAULT 'permanent'");
    }
};
