<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('org_designations', function (Blueprint $table) {
            if (! Schema::hasColumn('org_designations', 'is_top_level')) {
                $table->boolean('is_top_level')->default(false)->after('order_weight');
            }
        });
    }

    public function down(): void
    {
        Schema::table('org_designations', function (Blueprint $table) {
            if (Schema::hasColumn('org_designations', 'is_top_level')) {
                $table->dropColumn('is_top_level');
            }
        });
    }
};
