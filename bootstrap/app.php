<?php

use App\Modules\Identity\Console\CreateUserCommand;
use App\Modules\Identity\Http\Middleware\EnsureActiveConsoleUser;
use App\Modules\Identity\Http\Middleware\RequirePermission;
use App\Modules\Identity\Http\Middleware\SlideCustomerTokenExpiry;
use App\Shared\Http\Middleware\AssignRequestId;
use App\Shared\Http\Middleware\EnsureIdempotency;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(AssignRequestId::class);

        $middleware->encryptCookies(except: ['XSRF-TOKEN']);

        $middleware->alias([
            'idempotent' => EnsureIdempotency::class,
            'permission' => RequirePermission::class,
            'console.active' => EnsureActiveConsoleUser::class,
            'customer.token' => SlideCustomerTokenExpiry::class,
        ]);

        // Surface stacks (design § 5.1). Module route files use these group names.
        $middleware->group('surface.public', ['throttle:public']);
        $middleware->group('surface.app', ['auth:customer', 'customer.token', 'throttle:api']);
        $middleware->group('surface.admin', ['web', 'auth:staff', 'console.active:internal', 'throttle:api']);
        $middleware->group('surface.partner', ['web', 'auth:partner', 'console.active:partner', 'permission:partner.portal', 'throttle:api']);

        // API: never redirect an unauthenticated request to a login page.
        $middleware->redirectGuestsTo(fn (Request $request) => null);
    })
    ->withCommands([
        CreateUserCommand::class,
    ])
    ->withExceptions(function (Exceptions $exceptions) {
        // Every API response, error or not, is JSON with Laravel's error body:
        // { "message": "...", "errors": { "field": ["..."] } }.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // 404 for "not found" and "not visible" alike, without model names.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') && $e->getPrevious() instanceof ModelNotFoundException) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            return null;
        });
    })->create();
