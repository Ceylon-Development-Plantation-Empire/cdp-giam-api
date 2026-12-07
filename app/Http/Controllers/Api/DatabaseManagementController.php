<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DatabaseManagementController extends Controller
{
    /**
     * Generate and stream full SQL snapshot backup.
     */
    public function exportSnapshot(Request $request): StreamedResponse
    {
        $filename = "giam_database_backup_" . now()->format('Ymd_His') . ".sql";

        // A full copy of personal data leaves the system: record who took it
        app(\App\Services\Audit\AuditLoggerService::class)->log(
            action: 'DATABASE_SNAPSHOT_EXPORTED',
            entityType: 'Database',
            entityId: 'giam',
            afterData: ['filename' => $filename],
            request: $request
        );

        return response()->streamDownload(function () {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "-- GIAM Enterprise Database Snapshot\n");
            fwrite($handle, "-- Exported at: " . now()->toIso8601String() . "\n");
            fwrite($handle, "-- Server: MySQL 8.0+\n\n");
            fwrite($handle, "SET FOREIGN_KEY_CHECKS=0;\n\n");

            $tables = [
                'org_countries',
                'org_provinces',
                'org_zones',
                'org_regions',
                'org_groups',
                'org_branches',
                'org_departments',
                'org_designations',
                'employees',
                'users',
                'roles',
                'permissions',
                'model_has_roles',
                'model_has_permissions',
                'role_has_permissions',
                'giam_modules',
                'giam_permission_groups',
                'projects',
                'project_roles',
                'user_project_access',
                'user_project_roles',
                'project_access_requests',
                'sync_jobs',
                'user_creation_drafts',
                'password_reset_requests',
                'audit_logs',
            ];

            $redactedColumns = ['password', 'remember_token'];
            $pdo = DB::getPdo();

            foreach ($tables as $table) {
                if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                    continue;
                }

                // Table schema
                $createTable = DB::select("SHOW CREATE TABLE `{$table}`");
                if (! empty($createTable)) {
                    $prop = 'Create Table';
                    fwrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");
                    fwrite($handle, $createTable[0]->$prop . ";\n\n");
                }

                // Table rows (redact credential columns)
                $query = DB::table($table);
                $orderCol = \Illuminate\Support\Facades\Schema::hasColumn($table, 'id')
                    ? 'id'
                    : (\Illuminate\Support\Facades\Schema::getColumnListing($table)[0] ?? null);
                if ($orderCol) {
                    $query->orderBy($orderCol);
                }

                $query->chunk(200, function ($rows) use ($handle, $table, $redactedColumns, $pdo) {
                    foreach ($rows as $row) {
                        $rowArray = array_diff_key((array) $row, array_flip($redactedColumns));
                        $cols = array_map(fn ($c) => "`{$c}`", array_keys($rowArray));
                        $vals = array_map(function ($val) use ($pdo) {
                            if (is_null($val)) {
                                return 'NULL';
                            }

                            return $pdo->quote((string) $val);
                        }, array_values($rowArray));

                        fwrite($handle, "INSERT INTO `{$table}` (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ");\n");
                    }
                });
                fwrite($handle, "\n");
            }

            fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'application/sql',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
