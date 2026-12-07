<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Report\CsvReportGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DataExportController extends Controller
{
    /**
     * Allowlist of exportable tables, covering master org entities, identity, RBAC, and projects.
     */
    protected array $allowedTables = [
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
        'audit_logs',
        'projects',
        'project_roles',
        'user_project_access',
        'user_project_roles',
    ];

    /**
     * Sensitive columns strictly excluded from any export.
     */
    protected array $sensitiveColumns = [
        'password',
        'remember_token',
        'encrypted_client_secret',
        'key_hash',
        'client_secret',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Export a single database table as CSV with O(1) memory, composite key defense, and formula injection sanitization.
     */
    public function exportTable(Request $request): StreamedResponse
    {
        $table = $request->input('table');
        if (! in_array($table, $this->allowedTables, true)) {
            throw new HttpException(404, "Table '{$table}' is not permitted for export.");
        }

        $filename = "{$table}_export_" . now()->format('Ymd_His') . ".csv";

        // A table copy (often personal data) leaves the system: record who took it
        app(\App\Services\Audit\AuditLoggerService::class)->log(
            action: 'DATA_TABLE_EXPORTED',
            entityType: 'Database',
            entityId: $table,
            afterData: ['table' => $table, 'filename' => $filename],
            request: $request
        );

        return response()->streamDownload(function () use ($table) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            $columns = Schema::getColumnListing($table);

            // Filter out sensitive credential columns
            $filteredColumns = array_values(array_diff($columns, $this->sensitiveColumns));
            fputcsv($handle, $filteredColumns);

            $query = DB::table($table);
            if (Schema::hasColumn($table, 'id')) {
                $query->orderBy('id');
            }

            $query->chunk(500, function ($rows) use ($handle, $filteredColumns) {
                foreach ($rows as $row) {
                    $rowArray = (array) $row;
                    $line = [];
                    foreach ($filteredColumns as $col) {
                        $line[] = $rowArray[$col] ?? '';
                    }
                    fputcsv($handle, CsvReportGenerator::sanitizeCsvRow($line));
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * List all exportable tables.
     */
    public function getExportableTables(): \Illuminate\Http\JsonResponse
    {
        $tables = [];
        foreach ($this->allowedTables as $table) {
            if (Schema::hasTable($table)) {
                $tables[] = [
                    'table' => $table,
                    'name' => ucwords(str_replace(['org_', '_'], ['', ' '], $table)),
                    'count' => DB::table($table)->count(),
                ];
            }
        }

        return response()->json([
            'tables' => $tables,
        ]);
    }
}
