<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    /**
     * Block access to protected GIAM API & SSO endpoints while must_change_password is true.
     * Users can still call /auth/change-password, /auth/logout, and /auth/me.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->must_change_password) {
            return response()->json([
                'status' => 'error',
                'code' => 'PASSWORD_CHANGE_REQUIRED',
                'message' => 'You must change your temporary password before accessing GIAM or connected applications.',
            ], 403);
        }

        return $next($request);
    }
}
