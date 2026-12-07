<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function hasConstraint(string $table, string $constraint): bool
    {
        $db = DB::getDatabaseName();
        $row = DB::selectOne(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1',
            [$db, $table, $constraint]
        );

        return $row !== null;
    }

    private function addFkIfMissing(
        string $table,
        string $column,
        string $constraint,
        string $refTable,
        string $refColumn = 'id',
        string $onDelete = 'restrict'
    ): void {
        if ($this->hasConstraint($table, $constraint)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $constraint, $refTable, $refColumn, $onDelete) {
            $fk = $blueprint->foreign($column, $constraint)
                ->references($refColumn)->on($refTable)
                ->onUpdate('cascade');

            if ($onDelete === 'no action') {
                $fk->noActionOnDelete();
            } else {
                $fk->onDelete($onDelete);
            }
        });
    }

    private function dropFkIfExists(string $table, string $constraint): void
    {
        if (! $this->hasConstraint($table, $constraint)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($constraint) {
            $blueprint->dropForeign($constraint);
        });
    }

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // b. Foreign keys on paired *_id columns
        $this->addFkIfMissing('org_provinces', 'country_id', 'fk_provinces_country_id', 'org_countries');
        $this->addFkIfMissing('org_zones', 'province_id', 'fk_zones_province_id', 'org_provinces');
        $this->addFkIfMissing('org_regions', 'zonal_id', 'fk_regions_zonal_id', 'org_zones');
        $this->addFkIfMissing('org_branches', 'group_id', 'fk_branches_group_id', 'org_groups');
        $this->addFkIfMissing('org_branches', 'province_id', 'fk_branches_province_id', 'org_provinces');
        $this->addFkIfMissing('org_branches', 'zone_id', 'fk_branches_zone_id', 'org_zones');
        $this->addFkIfMissing('org_branches', 'region_id', 'fk_branches_region_id', 'org_regions');
        $this->addFkIfMissing('org_designations', 'department_id', 'fk_designations_department_id', 'org_departments');

        $this->addFkIfMissing('employees', 'country_id', 'fk_employees_country_id', 'org_countries');
        $this->addFkIfMissing('employees', 'province_id', 'fk_employees_province_id', 'org_provinces');
        $this->addFkIfMissing('employees', 'zonal_id', 'fk_employees_zonal_id', 'org_zones');
        $this->addFkIfMissing('employees', 'region_id', 'fk_employees_region_id', 'org_regions');
        $this->addFkIfMissing('employees', 'branch_id', 'fk_employees_branch_id', 'org_branches');
        $this->addFkIfMissing('employees', 'department_id', 'fk_employees_department_id', 'org_departments');
        $this->addFkIfMissing('employees', 'designation_id', 'fk_employees_designation_id', 'org_designations');
        $this->addFkIfMissing('employees', 'reporting_manager_id', 'fk_employees_reporting_manager_id', 'employees', 'id', 'no action');

        // a. Prevent self-reporting manager at DB level (MySQL 8 forbids CHECK on AUTO_INCREMENT/FK-action columns)
        DB::unprepared('DROP TRIGGER IF EXISTS trg_employees_no_self_manager_bi');
        DB::unprepared('
            CREATE TRIGGER trg_employees_no_self_manager_bi
            BEFORE INSERT ON employees
            FOR EACH ROW
            BEGIN
                IF (NEW.reporting_manager_code IS NOT NULL AND NEW.reporting_manager_code = NEW.employee_code) THEN
                    SIGNAL SQLSTATE "45000" SET MESSAGE_TEXT = "An employee cannot be their own reporting manager.";
                END IF;
            END
        ');

        DB::unprepared('DROP TRIGGER IF EXISTS trg_employees_no_self_manager_bu');
        DB::unprepared('
            CREATE TRIGGER trg_employees_no_self_manager_bu
            BEFORE UPDATE ON employees
            FOR EACH ROW
            BEGIN
                IF (NEW.reporting_manager_id IS NOT NULL AND NEW.reporting_manager_id = NEW.id)
                   OR (NEW.reporting_manager_code IS NOT NULL AND NEW.reporting_manager_code = NEW.employee_code) THEN
                    SIGNAL SQLSTATE "45000" SET MESSAGE_TEXT = "An employee cannot be their own reporting manager.";
                END IF;
            END
        ');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS trg_employees_no_self_manager_bu');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_employees_no_self_manager_bi');

        $this->dropFkIfExists('employees', 'fk_employees_reporting_manager_id');
        $this->dropFkIfExists('employees', 'fk_employees_designation_id');
        $this->dropFkIfExists('employees', 'fk_employees_department_id');
        $this->dropFkIfExists('employees', 'fk_employees_branch_id');
        $this->dropFkIfExists('employees', 'fk_employees_region_id');
        $this->dropFkIfExists('employees', 'fk_employees_zonal_id');
        $this->dropFkIfExists('employees', 'fk_employees_province_id');
        $this->dropFkIfExists('employees', 'fk_employees_country_id');

        $this->dropFkIfExists('org_designations', 'fk_designations_department_id');

        $this->dropFkIfExists('org_branches', 'fk_branches_region_id');
        $this->dropFkIfExists('org_branches', 'fk_branches_zone_id');
        $this->dropFkIfExists('org_branches', 'fk_branches_province_id');
        $this->dropFkIfExists('org_branches', 'fk_branches_group_id');

        $this->dropFkIfExists('org_regions', 'fk_regions_zonal_id');
        $this->dropFkIfExists('org_zones', 'fk_zones_province_id');
        $this->dropFkIfExists('org_provinces', 'fk_provinces_country_id');
    }
};
