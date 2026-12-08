<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\User\PendingCredentialDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Explicit, admin-triggered delivery of first credentials to bulk-imported accounts.
 */
class PendingCredentialController extends Controller
{
    public function __construct(
        protected PendingCredentialDeliveryService $service
    ) {}

    /**
     * GET /api/v1/users/pending-credentials?import_job={uuid}
     */
    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'import_job' => ['nullable', 'uuid'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->service->summary($validated['import_job'] ?? null),
        ]);
    }

    /**
     * POST /api/v1/users/pending-credentials/send
     * Body: { mode: "all" | "designations", designation_codes?: string[], import_job?: uuid }
     */
    public function send(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:all,designations'],
            'designation_codes' => ['required_if:mode,designations', 'array', 'max:500'],
            'designation_codes.*' => ['string', 'max:50'],
            'import_job' => ['nullable', 'uuid'],
        ]);

        $result = $this->service->send(
            $request->user(),
            $validated['mode'],
            $validated['designation_codes'] ?? [],
            $validated['import_job'] ?? null
        );

        return response()->json($result, 202);
    }
}
