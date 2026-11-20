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
        // 1. Countries table
        if (! Schema::hasTable('org_countries')) {
            Schema::create('org_countries', function (Blueprint $table) {
                $table->increments('id');
                $table->string('code', 50)->unique()->comment('Country code (e.g. SL, US, UK)');
                $table->string('name', 100)->comment('Country Name (e.g. Sri Lanka)');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        // 2. Groups table
        if (! Schema::hasTable('org_groups')) {
            Schema::create('org_groups', function (Blueprint $table) {
                $table->increments('id');
                $table->string('code', 50)->unique()->comment('Group code (e.g. CDPE)');
                $table->string('name', 150)->comment('Group Name (e.g. Ceylon Development Plantation Empire)');
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('org_groups');
        Schema::dropIfExists('org_countries');
    }
};
