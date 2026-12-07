<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'giam.can_login' => \App\Http\Middleware\EnsureUserCanLogin::class,
            'giam.password_changed' => \App\Http\Middleware\EnsurePasswordChanged::class,
            'giam.permission' => \App\Http\Middleware\RequireGiamPermission::class,
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'project.api_key' => \App\Http\Middleware\AuthenticateProjectApiKey::class,
            'project.resource' => \App\Http\Middleware\AuthorizeProjectResource::class,
        ]);
        $middleware->encryptCookies(except: [
            'giam_jwt_token',
        ]);
        $middleware->api(prepend: [
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Audit blocked privilege escalation. Runs while the response is built, after any DB
        // transaction around the request has rolled back. Returns null so the normal 403 JSON follows.
        $exceptions->render(function (\App\Exceptions\PrivilegeEscalationException $e, $request) {
            $e->audit();

            return null;
        });
        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        });
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => $e->getMessage() ?: 'Too Many Requests.',
                ], $e->getStatusCode(), $e->getHeaders());
            }
        });
    })->create();
