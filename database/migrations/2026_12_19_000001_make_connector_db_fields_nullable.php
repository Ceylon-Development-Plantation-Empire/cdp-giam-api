<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The "api" connector driver reads users over the project API, so it has no database login. */
    public function up(): void
    {
        Schema::table('project_connector_configs', function (Blueprint $table) {
            $table->string('db_host', 255)->nullable()->change();
            $table->string('db_database', 128)->nullable()->change();
            $table->string('db_username', 128)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Left nullable: rows created by the api driver have no values to restore.
    }
};
