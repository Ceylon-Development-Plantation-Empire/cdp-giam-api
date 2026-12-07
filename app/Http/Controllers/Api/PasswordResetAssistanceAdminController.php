<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PasswordResetRequest;
use App\Models\User;
use App\Services\Auth\PasswordResetAssistanceService;
use App\Services\Rbac\PermissionGrantAuthorityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PasswordResetAssistanceAdminController extends Controller
{
    public function __construct(
        protected PasswordResetAssistanceService $assistanceService,
        protected PermissionGrantAuthorityService $grantAuthorityService
    ) {}

    /**
     * List password reset requests.
     * Gated by USER_VIEW. Each row carries only the account summary the screen shows,
     * plus whether the signed-in admin may approve (USER_PASSWORD_RESET and authority
     * over the account) or reject (USER_UPDATE) it.
     */
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $query = PasswordResetRequest::with([
            'user' => fn ($q) => $q->withTrashed(),
            'reviewer:id,name,username',
        ]);

        if ($status && in_array($status, ['PENDING', 'APPROVED', 'REJECTED'])) {
            $query->where('status', $status);
        }

        $requests = $query->orderByDesc('requested_at')->paginate(15);

        $actor = $request->user();
        $mayReset = $actor?->hasPermissionTo('USER_PASSWORD_RESET') ?? false;
        $mayReject = $actor?->hasPermissionTo('USER_UPDATE') ?? false;

        $requests->setCollection($requests->getCollection()->map(function (PasswordResetRequest $row) use ($actor, $mayReset, $mayReject) {
            $user = $row->user;
            $pending = $row->status === 'PENDING';

            return [
                'id' => $row->id,
                'status' => $row->status,
                'requested_at' => $row->requested_at?->toIso8601String(),
                'reviewed_at' => $row->reviewed_at?->toIso8601String(),
                'resolution_notes' => $row->resolution_notes,
                'ip_address' => $row->ip_address,
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'employee_code' => $user->employee_code,
                    'user_type' => $user->user_type,
                    'is_active' => (bool) $user->is_active,
                    'deactivated' => $user->trashed(),
                ] : null,
                'reviewer' => $row->reviewer ? [
                    'id' => $row->reviewer->id,
                    'name' => $row->reviewer->name,
                    'username' => $row->reviewer->username,
                ] : null,
                'can_approve' => $pending && $mayReset && $user && ! $user->trashed()
                    && $this->grantAuthorityService->canChangeUser($actor, $user),
                'can_reject' => $pending && $mayReject,
            ];
        }));

        $counts = PasswordResetRequest::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json(array_merge($requests->toArray(), [
            'counts' => [
                'pending' => (int) ($counts['PENDING'] ?? 0),
                'approved' => (int) ($counts['APPROVED'] ?? 0),
                'rejected' => (int) ($counts['REJECTED'] ?? 0),
                'total' => (int) $counts->sum(),
            ],
        ]));
    }

    /**
     * Approve assistance request: resets the account's password.
     * Same rule as the admin password reset: USER_PASSWORD_RESET (route) and the
     * account must not be stronger than the approver.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $target = User::findOrFail(PasswordResetRequest::findOrFail($id)->user_id);
        $this->grantAuthorityService->authorizeUserChange($request->user(), $target, 'USER_PASSWORD_RESET');

        $updated = $this->assistanceService->approveRequest($id, $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Password reset assistance approved and temporary credentials generated.',
            'data' => $updated,
        ]);
    }

    /**
     * Reject assistance request.
     * Gated by USER_UPDATE.
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        $notes = $request->validate(['resolution_notes' => ['nullable', 'string', 'max:500']])['resolution_notes'] ?? null;
        $updated = $this->assistanceService->rejectRequest($id, $notes, $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Password reset assistance request rejected.',
            'data' => $updated,
        ]);
    }
}
