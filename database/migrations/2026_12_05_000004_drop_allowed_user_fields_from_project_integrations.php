<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Projects now receive one fixed, minimal identity payload
 * (giam_user_id, externalRef, username, email, name, employee_code, roles).
 * The per-project field allowlist is no longer used, so the column is removed.
 *
 * down() re-adds the column with an empty list for every row; the old per-project
 * lists cannot be restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('project_integrations', 'allowed_user_fields')) {
            Schema::table('project_integrations', function (Blueprint $table) {
                $table->dropColumn('allowed_user_fields');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('project_integrations', 'allowed_user_fields')) {
            Schema::table('project_integrations', function (Blueprint $table) {
                $table->json('allowed_user_fields')->nullable()->after('encrypted_client_secret')
                    ->comment('Whitelist JSON array of permitted fields for data projection');
            });
        }
    }
};
