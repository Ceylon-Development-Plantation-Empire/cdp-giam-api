<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email', 255)->nullable()->change();

            if (! Schema::hasColumn('users', 'temp_password_expires_at')) {
                $table->timestamp('temp_password_expires_at')->nullable()->after('must_change_password');
            }
            if (! Schema::hasColumn('users', 'password_change_count')) {
                $table->unsignedInteger('password_change_count')->default(0)->after('password_changed_at');
            }
            if (! Schema::hasColumn('users', 'password_change_window_start')) {
                $table->timestamp('password_change_window_start')->nullable()->after('password_change_count');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'password_change_window_start')) {
                $table->dropColumn('password_change_window_start');
            }
            if (Schema::hasColumn('users', 'password_change_count')) {
                $table->dropColumn('password_change_count');
            }
            if (Schema::hasColumn('users', 'temp_password_expires_at')) {
                $table->dropColumn('temp_password_expires_at');
            }
        });
    }
};
