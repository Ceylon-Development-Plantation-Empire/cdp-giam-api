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
        // 1. org_provinces
        Schema::table('org_provinces', function (Blueprint $table) {
            if (! Schema::hasColumn('org_provinces', 'country_id')) {
                $table->unsignedInteger('country_id')->nullable()->after('id');
            }
            if (! Schema::hasColumn('org_provinces', 'country_code')) {
                $table->string('country_code', 50)->nullable()->after('country_id');
            }
        });

        // 2. org_zones
        Schema::table('org_zones', function (Blueprint $table) {
            if (! Schema::hasColumn('org_zones', 'province_id')) {
                $table->unsignedInteger('province_id')->nullable()->after('id');
            }
        });

        // 3. org_regions
        Schema::table('org_regions', function (Blueprint $table) {
            if (! Schema::hasColumn('org_regions', 'zonal_id')) {
                $table->unsignedInteger('zonal_id')->nullable()->after('id');
            }
        });

        // 4. org_branches
        Schema::table('org_branches', function (Blueprint $table) {
            if (! Schema::hasColumn('org_branches', 'group_id')) {
                $table->unsignedInteger('group_id')->nullable()->after('id');
            }
            if (! Schema::hasColumn('org_branches', 'province_id')) {
                $table->unsignedInteger('province_id')->nullable()->after('group_id');
            }
            if (! Schema::hasColumn('org_branches', 'zone_id')) {
                $table->unsignedInteger('zone_id')->nullable()->after('province_id');
            }
            if (! Schema::hasColumn('org_branches', 'region_id')) {
                $table->unsignedInteger('region_id')->nullable()->after('zone_id');
            }
            if (! Schema::hasColumn('org_branches', 'address_line1')) {
                $table->string('address_line1', 255)->nullable()->after('city');
            }
            if (! Schema::hasColumn('org_branches', 'address_line2')) {
                $table->string('address_line2', 255)->nullable()->after('address_line1');
            }
            if (! Schema::hasColumn('org_branches', 'postal_code')) {
                $table->string('postal_code', 20)->nullable()->after('address_line2');
            }
            if (! Schema::hasColumn('org_branches', 'phone_primary')) {
                $table->string('phone_primary', 50)->nullable()->after('postal_code');
            }
            if (! Schema::hasColumn('org_branches', 'phone_secondary')) {
                $table->string('phone_secondary', 50)->nullable()->after('phone_primary');
            }
            if (! Schema::hasColumn('org_branches', 'email')) {
                $table->string('email', 150)->nullable()->after('phone_secondary');
            }
            if (! Schema::hasColumn('org_branches', 'fax')) {
                $table->string('fax', 50)->nullable()->after('email');
            }
            if (! Schema::hasColumn('org_branches', 'opening_date')) {
                $table->date('opening_date')->nullable()->after('fax');
            }
            if (! Schema::hasColumn('org_branches', 'branch_type')) {
                $table->string('branch_type', 50)->nullable()->after('opening_date');
            }
            if (! Schema::hasColumn('org_branches', 'latitude')) {
                $table->decimal('latitude', 10, 7)->nullable()->after('branch_type');
            }
            if (! Schema::hasColumn('org_branches', 'longitude')) {
                $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            }
            if (! Schema::hasColumn('org_branches', 'is_head_office')) {
                $table->boolean('is_head_office')->default(false)->after('is_active');
            }
        });

        // 5. org_departments
        Schema::table('org_departments', function (Blueprint $table) {
            if (! Schema::hasColumn('org_departments', 'description')) {
                $table->text('description')->nullable()->after('name');
            }
            if (! Schema::hasColumn('org_departments', 'head_id')) {
                $table->unsignedBigInteger('head_id')->nullable()->after('description');
            }
            if (! Schema::hasColumn('org_departments', 'head_code')) {
                $table->string('head_code', 50)->nullable()->after('head_id');
            }
        });

        // 6. org_designations
        Schema::table('org_designations', function (Blueprint $table) {
            if (! Schema::hasColumn('org_designations', 'department_id')) {
                $table->unsignedInteger('department_id')->nullable()->after('id');
            }
            if (! Schema::hasColumn('org_designations', 'level')) {
                $table->string('level', 50)->nullable()->after('name');
            }
            if (! Schema::hasColumn('org_designations', 'order_weight')) {
                $table->integer('order_weight')->default(0)->after('level');
            }
            if (! Schema::hasColumn('org_designations', 'description')) {
                $table->text('description')->nullable()->after('order_weight');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('org_designations', function (Blueprint $table) {
            $table->dropColumn(['department_id', 'level', 'order_weight', 'description']);
        });

        Schema::table('org_departments', function (Blueprint $table) {
            $table->dropColumn(['description', 'head_id', 'head_code']);
        });

        Schema::table('org_branches', function (Blueprint $table) {
            $table->dropColumn([
                'group_id', 'province_id', 'zone_id', 'region_id',
                'address_line1', 'address_line2', 'postal_code',
                'phone_primary', 'phone_secondary', 'email', 'fax',
                'opening_date', 'branch_type', 'latitude', 'longitude', 'is_head_office',
            ]);
        });

        Schema::table('org_regions', function (Blueprint $table) {
            $table->dropColumn(['zonal_id']);
        });

        Schema::table('org_zones', function (Blueprint $table) {
            $table->dropColumn(['province_id']);
        });

        Schema::table('org_provinces', function (Blueprint $table) {
            $table->dropColumn(['country_id', 'country_code']);
        });
    }
};
