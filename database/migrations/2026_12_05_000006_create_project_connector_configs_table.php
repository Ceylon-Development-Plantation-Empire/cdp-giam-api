<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-project database connector settings. GIAM reads a project's users and roles
 * (and links existing users) straight from the project's database, so project code
 * does not change. The database password is stored encrypted with APP_KEY.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_connector_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained('projects')->cascadeOnDelete();
            $table->string('driver', 40)->default('laravel_spatie');
            $table->string('db_host', 255);
            $table->unsignedInteger('db_port')->default(3306);
            $table->string('db_database', 128);
            $table->string('db_username', 128);
            $table->text('db_password_encrypted')->nullable()->comment('Encrypted with APP_KEY; never returned by the API');
            $table->json('settings')->nullable()->comment('Table / column names in the project database');
            $table->boolean('is_enabled')->default(false);
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_status', 20)->nullable();
            $table->string('last_test_error', 500)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_connector_configs');
    }
};
