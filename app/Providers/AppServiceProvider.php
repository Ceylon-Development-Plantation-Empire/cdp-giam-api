<?php

namespace App\Providers;

use App\Models\User;
use App\Observers\UserObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Model Observers
        User::observe(UserObserver::class);

        // A. Auth limiter (login attempts)
        RateLimiter::for('auth', function (Request $request) {
            $identifier = (string) ($request->input('login') ?? $request->input('username') ?? $request->input('email') ?? 'guest');
            $perMinute = (int) config('app.auth_rate_limit_per_minute', 60);
            return Limit::perMinute($perMinute)->by($request->ip() . '|' . $identifier);
        });

        // B. Password reset limiter (forgot-password, reset, assistance)
        RateLimiter::for('password-reset', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // B2. Admin-initiated password reset limiter: per acting admin AND per target user (not per IP)
        RateLimiter::for('admin-password-reset', function (Request $request) {
            $actorId = $request->user()?->id ?? 'guest';
            $targetId = (string) $request->route('id');
            return [
                Limit::perMinute(5)->by('admin-reset-actor:' . $actorId),
                Limit::perHour(3)->by('admin-reset-target:' . $targetId),
            ];
        });

        // C. SSO limiter (authorize, token exchange)
        RateLimiter::for('sso', function (Request $request) {
            return Limit::perMinute(15)->by($request->user()?->id ?? $request->ip());
        });

        // D. Sensitive write limiter (user/employee creation, access assignment, role change, revoke)
        RateLimiter::for('sensitive-writes', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?? $request->ip());
        });

        // E. Integration API limiter (server-to-server endpoints)
        RateLimiter::for('integration', function (Request $request) {
            $clientIdentity = $request->header('X-Client-ID')
                ?? $request->header('X-Project-Code')
                ?? $request->bearerToken()
                ?? $request->ip();
            return Limit::perMinute(60)->by((string) $clientIdentity);
        });

        // F. Catalog sync limiter
        RateLimiter::for('catalog-sync', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?? $request->ip());
        });

        // G. General authenticated API limiter
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->id ?? $request->ip());
        });

        // H. Inbound Project Resource API limiter
        RateLimiter::for('project-resource-api', function (Request $request) {
            $project = $request->attributes->get('authenticated_project');
            $apiKey = $request->attributes->get('authenticated_api_key');
            $identifier = $project ? 'proj_' . $project->id . '_key_' . ($apiKey?->id ?? 'unknown') : $request->ip();
            $perMinute = (int) config('app.project_resource_rate_limit_per_minute', 120);
            return Limit::perMinute($perMinute)->by($identifier);
        });
    }
}
