<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('org_countries', function (Blueprint $table) {
            if (! Schema::hasColumn('org_countries', 'description')) {
                $table->string('description')->nullable()->after('name');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('org_countries', function (Blueprint $table) {
            if (Schema::hasColumn('org_countries', 'description')) {
                $table->dropColumn('description');
            }
        });
    }
};
