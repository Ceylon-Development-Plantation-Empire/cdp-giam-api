<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Import\BulkImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BulkImportController extends Controller
{
    public function __construct(
        protected BulkImportService $importService
    ) {}

    /**
     * Download CSV template for any specified entity.
     */
    public function downloadTemplate(string $entity): StreamedResponse
    {
        $headers = $this->importService->getTemplateHeaders($entity);
        $filename = "vector_giam_{$entity}_template.csv";

        return response()->streamDownload(function () use ($headers) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, $headers);
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Universal bulk import for any specified entity.
     */
    public function import(string $entity, Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:20480',
        ]);

        try {
            $result = $this->importService->importEntity(
                entity: $entity,
                file: $request->file('file'),
                actor: $request->user()
            );

            return response()->json($result, 200);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Legacy route: Download plain Employee CSV template.
     */
    public function downloadEmployeeTemplate(): StreamedResponse
    {
        return $this->downloadTemplate('employees');
    }

    /**
     * Legacy route: Bulk import Employees from uploaded CSV.
     */
    public function importEmployees(Request $request): JsonResponse
    {
        return $this->import('employees', $request);
    }

    /**
     * Legacy route: Download plain User / Principal CSV template.
     */
    public function downloadUserTemplate(): StreamedResponse
    {
        return $this->downloadTemplate('users');
    }

    /**
     * Legacy route: Bulk import Users / Principals from uploaded CSV.
     */
    public function importUsers(Request $request): JsonResponse
    {
        return $this->import('users', $request);
    }
}
