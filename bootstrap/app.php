<?php

use App\Http\Middleware\AuthenticateAgent;
use App\Http\Middleware\AuthenticateScanner;
use App\Http\Middleware\BasicAuthMiddleware;
use App\Http\Middleware\CheckIfUserBlocked;
use App\Http\Middleware\CheckSubscription;
use App\Http\Middleware\EnsureAgeVerified;
use App\Http\Middleware\EnsureFullSession;
use App\Http\Middleware\EnsureWidgetWriteAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PaddleIpMiddleware;
use App\Http\Middleware\WidgetAuthMiddleware;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);
        $middleware->api(prepend: [
            EnsureFrontendRequestsAreStateful::class,
            'throttle:api',
            SubstituteBindings::class,
        ]);
        $middleware->group('widget', [
            WidgetAuthMiddleware::class,
            'throttle:api',
            SubstituteBindings::class,
        ]);
        // Embedded widget routes (/api/widget): public key only
        $middleware->group('widget.embed', [
            WidgetAuthMiddleware::class.':'.WidgetAuthMiddleware::ONLY_PUBLIC,
            'throttle:api',
            SubstituteBindings::class,
        ]);
        $middleware->alias([
            'verified' => EnsureEmailIsVerified::class,
            'widget.auth' => WidgetAuthMiddleware::class,
            'widget.write' => EnsureWidgetWriteAccess::class,
            'subscription' => CheckSubscription::class,
            'paddleIp' => PaddleIpMiddleware::class,
            'scanner.auth' => AuthenticateScanner::class,
            'agent.auth' => AuthenticateAgent::class,
            'blocked.check' => CheckIfUserBlocked::class,
            'basic.auth' => BasicAuthMiddleware::class,
            'full.session' => EnsureFullSession::class,
            'age.verified' => EnsureAgeVerified::class,
            'abilities' => CheckAbilities::class,
        ]);
        $middleware->validateCsrfTokens(except: [
            'api/pwa/*',
            'api/scanner/*',
            'api/v1/agent/*',
            'api/v1/signup/*',
            'api/widget/*',
            'api/guests/*',
            'billing/webhook/paddle',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // PHP discards $_POST and $_FILES once post_max_size is exceeded, so the
        // request reaches validation with no files at all. Without this the user
        // would see "please select an archive" instead of a size error.
        $exceptions->render(function (PostTooLargeException $e, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'success' => false,
                'valid' => false,
                'error' => 'Der Upload ist zu groß. Pro Upload sind maximal 100 MB möglich.',
                'errors' => ['Der Upload ist zu groß. Pro Upload sind maximal 100 MB möglich.'],
            ], 413);
        });
    })->create();
