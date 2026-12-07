<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master data (territory, branches, departments, designations ...) stays in GIAM only.
 * GIAM no longer pushes master data to projects, so the distribution tables and the
 * project_integrations distribution columns are removed.
 *
 * WARNING: up() deletes all distribution history rows and settings permanently.
 * down() recreates the empty structures only; rows cannot be restored.
 */
return new class extends Migration
{
    private const INTEGRATION_COLUMNS = [
        'master_data_distribution_enabled',
        'master_data_receive_endpoint',
        'supported_master_data_entities',
        'last_master_data_sync_at',
    ];

    public function up(): void
    {
        // Child table first (foreign key to master_data_distributions).
        Schema::dropIfExists('master_data_distribution_targets');
        Schema::dropIfExists('master_data_distributions');
        Schema::dropIfExists('master_data_distribution_settings');

        $existing = array_values(array_filter(
            self::INTEGRATION_COLUMNS,
            fn (string $col) => Schema::hasColumn('project_integrations', $col)
        ));
        if ($existing !== []) {
            Schema::table('project_integrations', function (Blueprint $table) use ($existing) {
                $table->dropColumn($existing);
            });
        }
    }

    public function down(): void
    {
        Schema::table('project_integrations', function (Blueprint $table) {
            if (! Schema::hasColumn('project_integrations', 'master_data_distribution_enabled')) {
                $table->boolean('master_data_distribution_enabled')->default(false)->after('sync_enabled');
            }
            if (! Schema::hasColumn('project_integrations', 'master_data_receive_endpoint')) {
                $table->string('master_data_receive_endpoint', 255)->nullable()->default('/master-data/receive')->after('master_data_distribution_enabled');
            }
            if (! Schema::hasColumn('project_integrations', 'supported_master_data_entities')) {
                $table->json('supported_master_data_entities')->nullable()->after('master_data_receive_endpoint');
            }
            if (! Schema::hasColumn('project_integrations', 'last_master_data_sync_at')) {
                $table->timestamp('last_master_data_sync_at')->nullable()->after('last_sync_catalog_at');
            }
        });

        if (! Schema::hasTable('master_data_distribution_settings')) {
            Schema::create('master_data_distribution_settings', function (Blueprint $table) {
                $table->id();
                $table->enum('default_distribution_mode', ['none', 'selected', 'all'])->default('none');
                $table->json('default_project_ids')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('master_data_distributions')) {
            Schema::create('master_data_distributions', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->string('entity_type', 40);
                $table->unsignedBigInteger('source_record_id');
                $table->string('record_code', 100);
                $table->string('record_name', 255);
                $table->enum('operation', ['create', 'update']);
                $table->string('source_project', 50)->default('giam');
                $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->json('payload');
                $table->unsignedInteger('payload_version')->default(1);
                $table->enum('distribution_mode', ['none', 'selected', 'all'])->default('none');
                $table->enum('status', ['GIAM_ONLY', 'PENDING', 'PROCESSING', 'COMPLETED', 'PARTIAL_FAILURE', 'FAILED'])->default('GIAM_ONLY');
                $table->timestamps();

                $table->index(['entity_type', 'source_record_id'], 'mdd_entity_record_idx');
                $table->index('status', 'mdd_status_idx');
            });
        }

        if (! Schema::hasTable('master_data_distribution_targets')) {
            Schema::create('master_data_distribution_targets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('distribution_id')->constrained('master_data_distributions')->cascadeOnDelete();
                $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $table->string('target_project_code', 50);
                $table->char('idempotency_key', 36)->unique();
                $table->enum('status', ['PENDING', 'PROCESSING', 'DISTRIBUTED', 'ALREADY_SYNCHRONIZED', 'FAILED', 'CONFLICT', 'RETRY_REQUIRED'])->default('PENDING');
                $table->unsignedInteger('attempts')->default(0);
                $table->unsignedSmallInteger('response_code')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('last_attempt_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->json('attempt_history')->nullable();
                $table->timestamps();

                $table->unique(['distribution_id', 'project_id'], 'mddt_dist_project_unique');
                $table->index('status', 'mddt_status_idx');
            });
        }
    }
};
