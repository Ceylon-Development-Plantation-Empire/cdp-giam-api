<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('project_integrations', 'allow_giam_passwords')) {
            Schema::table('project_integrations', function (Blueprint $table) {
                $table->boolean('allow_giam_passwords')->default(false)->after('sync_enabled');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('project_integrations', 'allow_giam_passwords')) {
            Schema::table('project_integrations', function (Blueprint $table) {
                $table->dropColumn('allow_giam_passwords');
            });
        }
    }
};
