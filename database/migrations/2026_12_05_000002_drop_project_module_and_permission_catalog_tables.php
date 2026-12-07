<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GIAM keeps only each project's ROLE NAMES (project_roles). The project owns what each
 * role can do, so the copied modules / permission groups / permissions are removed.
 *
 * WARNING: up() deletes all rows in these three tables permanently.
 * down() recreates the empty table structures only; rows cannot be restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Child tables first (foreign keys).
        Schema::dropIfExists('project_permissions');
        Schema::dropIfExists('project_permission_groups');
        Schema::dropIfExists('project_modules');
    }

    public function down(): void
    {
        if (! Schema::hasTable('project_modules')) {
            Schema::create('project_modules', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                $table->string('external_module_id', 100)->comment('ID owned by target project');
                $table->string('code', 50)->comment('Module identifier within project');
                $table->string('name', 100);
                $table->string('description', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_synced_at')->nullable();

                $table->unique(['project_id', 'external_module_id'], 'project_modules_external_unique');
                $table->index(['project_id', 'code'], 'project_modules_lookup_idx');
                $table->foreign('project_id', 'fk_project_modules_project')
                    ->references('id')->on('projects')
                    ->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('project_permission_groups')) {
            Schema::create('project_permission_groups', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                $table->unsignedBigInteger('project_module_id')->nullable()->comment('Optional linkage to module');
                $table->string('external_group_id', 100)->comment('Group ID owned by target project');
                $table->string('code', 50);
                $table->string('name', 100);
                $table->string('description', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_synced_at')->nullable();

                $table->unique(['project_id', 'external_group_id'], 'project_perm_groups_external_unique');
                $table->index('project_module_id', 'project_perm_groups_module_idx');
                $table->foreign('project_id', 'fk_project_perm_groups_project')
                    ->references('id')->on('projects')
                    ->onDelete('cascade');
                $table->foreign('project_module_id', 'fk_project_perm_groups_module')
                    ->references('id')->on('project_modules')
                    ->onDelete('set null');
            });
        }

        if (! Schema::hasTable('project_permissions')) {
            Schema::create('project_permissions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                $table->unsignedBigInteger('project_permission_group_id')->nullable();
                $table->string('external_permission_id', 100)->comment('Permission ID owned by project');
                $table->string('code', 50);
                $table->string('name', 100);
                $table->string('description', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_synced_at')->nullable();

                $table->unique(['project_id', 'external_permission_id'], 'project_permissions_external_unique');
                $table->index('project_permission_group_id', 'project_permissions_group_idx');
                $table->foreign('project_id', 'fk_project_permissions_project')
                    ->references('id')->on('projects')
                    ->onDelete('cascade');
                $table->foreign('project_permission_group_id', 'fk_project_permissions_group')
                    ->references('id')->on('project_permission_groups')
                    ->onDelete('set null');
            });
        }
    }
};
