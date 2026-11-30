<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Supports the confirmed business rule: an Employee must have at least ONE
     * of email or phone_primary (each individually optional).
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE employees MODIFY COLUMN email VARCHAR(255) NULL');
            DB::statement('ALTER TABLE employees MODIFY COLUMN phone VARCHAR(30) NULL');
            DB::statement('ALTER TABLE employees MODIFY COLUMN phone_primary VARCHAR(30) NULL');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $hasNulls = DB::table('employees')
                ->whereNull('email')
                ->orWhereNull('phone')
                ->orWhereNull('phone_primary')
                ->exists();

            if (! $hasNulls) {
                DB::statement('ALTER TABLE employees MODIFY COLUMN email VARCHAR(255) NOT NULL');
                DB::statement('ALTER TABLE employees MODIFY COLUMN phone VARCHAR(30) NOT NULL');
                DB::statement('ALTER TABLE employees MODIFY COLUMN phone_primary VARCHAR(30) NOT NULL');
            }
        }
    }
};
