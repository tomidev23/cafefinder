<?php

use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureCurrentCashierSession;
use App\Http\Middleware\EnsureAdminTwoFactor;
use App\Http\Middleware\HandleInertiaRequests;
use App\Services\PostAuthRedirect;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (Request $request): string => $request->is('admin', 'admin/*')
            ? route('admin.login')
            : route('login'));

        $middleware->web(append: [
            EnsureActiveAccount::class,
            EnsureCurrentCashierSession::class,
            EnsureAdminTwoFactor::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['pin', 'cashier_pin', 'current_password', 'code', 'authenticator_code', 'recovery_code', 'secret']);

        $exceptions->render(function (Throwable $exception, Request $request): void {
            foreach (['pin', 'cashier_pin', 'current_password', 'code', 'authenticator_code', 'recovery_code', 'secret'] as $field) {
                $request->request->remove($field);
                $request->query->remove($field);

                if ($request->isJson()) {
                    $request->json()->remove($field);
                }
            }
        });

        $exceptions->render(function (ValidationException $exception, Request $request): void {
            if (! $request->isMethod('POST') || $request->expectsJson()) {
                return;
            }

            $fallback = match ($request->path()) {
                'login' => route('login', absolute: false),
                'admin/login' => route('admin.login', absolute: false),
                'login/cashier' => route('login', ['role' => 'cashier'], absolute: false),
                'register' => route('register', absolute: false),
                'confirm-password' => route('password.confirm', absolute: false),
                default => null,
            };

            if ($fallback !== null) {
                $exception->redirectTo(app(PostAuthRedirect::class)->validationDestination($request, $fallback));
            }
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
