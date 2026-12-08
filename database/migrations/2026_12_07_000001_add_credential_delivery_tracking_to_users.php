<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bulk-imported users no longer receive a temporary password during the upload.
 * These columns record which accounts are still waiting for their first credentials,
 * which import created them, and when credentials were finally sent.
 *
 * credentials_status: NULL (not tracked), PENDING, QUEUED, SENT, FAILED
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'credentials_status')) {
                $table->string('credentials_status', 20)->nullable()->after('temp_password_expires_at')->index();
            }
            if (! Schema::hasColumn('users', 'credentials_import_job_id')) {
                $table->unsignedBigInteger('credentials_import_job_id')->nullable()->after('credentials_status')->index();
                $table->foreign('credentials_import_job_id')->references('id')->on('import_jobs')->nullOnDelete();
            }
            if (! Schema::hasColumn('users', 'credentials_sent_at')) {
                $table->timestamp('credentials_sent_at')->nullable()->after('credentials_import_job_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'credentials_import_job_id')) {
                $table->dropForeign(['credentials_import_job_id']);
                $table->dropIndex(['credentials_import_job_id']);
                $table->dropColumn('credentials_import_job_id');
            }
            if (Schema::hasColumn('users', 'credentials_status')) {
                $table->dropIndex(['credentials_status']);
                $table->dropColumn('credentials_status');
            }
            if (Schema::hasColumn('users', 'credentials_sent_at')) {
                $table->dropColumn('credentials_sent_at');
            }
        });
    }
};
