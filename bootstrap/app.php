<?php

use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\HandleInertiaRequests;
use App\Inventory\Exceptions\InventoryException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['feature' => EnsureFeatureEnabled::class]);
        $middleware->web(append: [
            EnsureActiveAccount::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->map(
            InventoryException::class,
            fn (InventoryException $exception): ValidationException => ValidationException::withMessages([
                $exception->field() => $exception->getMessage(),
            ]),
        );

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            if ($request->routeIs('hr.employees.private.*', 'hr.employees.payroll-details.*', 'hr.employees.compensation.*', 'hr.employees.leave-balances.*', 'hr.leave-requests.*', 'hr.payroll-components.*', 'hr.payroll-runs.*')) {
                if ($exception instanceof ValidationException && $request->hasSession()) {
                    $request->session()->forget('_old_input');
                }

                if ($response->isClientError() || $response->isServerError()) {
                    $response->headers->set('Cache-Control', 'private, no-store');

                    if (! $exception instanceof ValidationException) {
                        $status = $response->getStatusCode();
                        $message = Response::$statusTexts[$status] ?? 'Request failed';

                        return $request->expectsJson()
                            ? response()->json(['message' => $message], $status, ['Cache-Control' => 'private, no-store'])
                            : response($message, $status, ['Cache-Control' => 'private, no-store']);
                    }
                }

                return $response;
            }

            $action = match ($request->route()?->getName()) {
                'users.store' => 'create',
                'users.update' => 'update',
                'users.destroy' => 'delete',
                default => null,
            };
            $status = $exception instanceof AuthenticationException ? 401 : $response->getStatusCode();

            if ($action === null || ! $request->headers->has('X-Inertia') || $status < 400) {
                return $response;
            }

            $reason = match ($status) {
                401, 419 => 'Your session has expired. Open the sign-in page and try again.',
                403 => 'You do not have permission to perform this action.',
                404 => 'This user no longer exists. Return to the directory and refresh the list.',
                409 => 'The record changed. Refresh the page before trying again.',
                429 => 'Too many requests. Wait a moment and try again.',
                default => 'The request could not be completed. Refresh the directory to check the result before trying again.',
            };

            return response()->json(['userActionError' => "Could not {$action} the user. {$reason}"], $status);
        });
    })->create();
