<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DataExportController extends Controller
{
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
    ];

    /**
     * Export a single database table as CSV.
     */
    public function exportTable(Request $request): StreamedResponse
    {
        $table = $request->input('table');
        if (! in_array($table, $this->allowedTables)) {
            throw new HttpException(404, "Table '{$table}' is not permitted for export.");
        }

        $filename = "{$table}_export_" . now()->format('Ymd_His') . ".csv";

        return response()->streamDownload(function () use ($table) {
            $handle = fopen('php://output', 'w');
            $columns = Schema::getColumnListing($table);

            // Filter out sensitive columns
            $filteredColumns = array_diff($columns, ['password', 'remember_token']);
            fputcsv($handle, $filteredColumns);

            DB::table($table)->orderBy('id')->chunk(500, function ($rows) use ($handle, $filteredColumns) {
                foreach ($rows as $row) {
                    $rowArray = (array) $row;
                    $line = [];
                    foreach ($filteredColumns as $col) {
                        $line[] = $rowArray[$col] ?? '';
                    }
                    fputcsv($handle, $line);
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
            $tables[] = [
                'table' => $table,
                'name' => ucwords(str_replace(['org_', '_'], ['', ' '], $table)),
                'count' => DB::table($table)->count(),
            ];
        }

        return response()->json([
            'tables' => $tables,
        ]);
    }
}
