<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GIAM stores only user -> project -> ONE role name. Projects own and enforce
 * permissions, so per-user "direct permission overrides" are removed.
 *
 * WARNING: up() deletes all rows in user_project_permissions permanently.
 * down() recreates the empty table structure only; rows cannot be restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('user_project_permissions');
    }

    public function down(): void
    {
        if (Schema::hasTable('user_project_permissions')) {
            return;
        }

        Schema::create('user_project_permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_project_access_id');
            $table->unsignedBigInteger('project_permission_id');
            $table->string('external_permission_id', 100)->comment('Preserved target permission reference');
            $table->boolean('is_granted')->default(true)->comment('1 = Explicit grant, 0 = Explicit deny');
            $table->timestamp('assigned_at')->useCurrent();

            $table->unique(['user_project_access_id', 'project_permission_id'], 'user_proj_perm_unique');
            $table->index('project_permission_id', 'user_proj_perm_perm_idx');

            $table->foreign('user_project_access_id', 'fk_upp_access')
                ->references('id')->on('user_project_access')
                ->onDelete('cascade');
            $table->foreign('project_permission_id', 'fk_upp_permission')
                ->references('id')->on('project_permissions')
                ->onDelete('cascade');
        });
    }
};
