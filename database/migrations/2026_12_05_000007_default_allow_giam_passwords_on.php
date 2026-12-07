<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * New project integrations accept GIAM passwords by default (one password for all projects).
 * Existing integrations keep their current setting; switch them on in the Project Registry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_integrations', function (Blueprint $table) {
            $table->boolean('allow_giam_passwords')->default(true)->change();
        });
    }

    public function down(): void
    {
        Schema::table('project_integrations', function (Blueprint $table) {
            $table->boolean('allow_giam_passwords')->default(false)->change();
        });
    }
};
