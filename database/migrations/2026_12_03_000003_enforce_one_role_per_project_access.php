<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_project_roles', function (Blueprint $table) {
            $table->unique('user_project_access_id', 'user_proj_roles_one_per_access_unique');
        });
    }

    public function down(): void
    {
        Schema::table('user_project_roles', function (Blueprint $table) {
            $table->dropUnique('user_proj_roles_one_per_access_unique');
        });
    }
};
