<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ensures users.token_version exists on fresh installs.
 *
 * The 3 historical 2026_09_11_000001-000003 records remain in the `migrations`
 * table on existing environments (000003 was superseded by 2026_11_23_000001)
 * and are intentionally left untouched to preserve migration history.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'token_version')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedInteger('token_version')->default(0)->after('version');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'token_version')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('token_version');
            });
        }
    }
};
