<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectIdentityController extends Controller
{
    /**
     * GET /api/v1/integrations/users/{giamUserId}
     *
     * Answers only for people the calling project has been given: anyone else is "not found",
     * so a project key cannot be used to look through the GIAM directory.
     */
    public function show(Request $request, int $giamUserId): JsonResponse
    {
        $project = $request->attributes->get('authenticated_project');

        $access = UserProjectAccess::with(['roles' => fn ($q) => $q->where('is_active', true)])
            ->where('user_id', $giamUserId)
            ->where('project_id', $project->id)
            ->first();
        $user = $access ? User::withTrashed()->with('employee')->find($giamUserId) : null;

        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'No user with this GIAM id for this project.'], 404);
        }

        $active = ! $user->trashed() && $user->is_active && $user->can_login
            && (! $user->employee || $user->employee->is_active);
        $role = $access->roles->first();

        return response()->json([
            'status' => 'success',
            'data' => [
                'giam_user_id' => $user->id,
                'active' => $active,
                'access' => [
                    'status' => $access->status,
                    'allowed' => $active && $access->status === 'ACTIVE' && $role !== null,
                    'role' => $role ? ['id' => $role->external_role_id, 'name' => $role->name] : null,
                ],
                'identity' => [
                    'username' => $user->username,
                    'name' => $user->name,
                    'email' => $user->email,
                    'employee_code' => $user->employee_code,
                ],
            ],
        ]);
    }
}
