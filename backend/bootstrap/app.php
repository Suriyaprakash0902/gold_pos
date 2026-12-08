<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        // Tenant context MUST exist before route-model binding resolves {product}, {sale}, ...
        // otherwise records would be looked up outside the caller's tenant scope.
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\InitializeTenantContext::class,
        );
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\EnsurePlatformAdmin::class,
        );
        $middleware->prepend(AssignRequestId::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->trustProxies(at: '*');
        $middleware->encryptCookies(except: []);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([ValidationException::class]);
        // Consistent JSON errors for the API; never leak stack traces.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $rid = $request->attributes->get('request_id');
            if ($e instanceof ValidationException) {
                $errors = $e->errors();
                $code = isset($errors['approval_required']) ? 'approval_required' : 'validation_error';

                return response()->json(['message' => collect($errors)->flatten()->first() ?? 'The given data was invalid.', 'code' => $code, 'errors' => $errors, 'request_id' => $rid], 422);
            }
            if ($e instanceof AuthenticationException) {
                return response()->json(['message' => 'Please sign in.', 'code' => 'unauthenticated', 'request_id' => $rid], 401);
            }
            if ($e instanceof AuthorizationException) {
                return response()->json(['message' => $e->getMessage() ?: 'You do not have permission to do this.', 'code' => 'forbidden', 'request_id' => $rid], 403);
            }
            if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
                return response()->json(['message' => 'Not found.', 'code' => 'not_found', 'request_id' => $rid], 404);
            }
            if ($e instanceof HttpExceptionInterface) {
                return response()->json(['message' => $e->getMessage() ?: 'Request failed.', 'code' => 'http_'.$e->getStatusCode(), 'request_id' => $rid], $e->getStatusCode(), $e->getHeaders());
            }
            if ($e instanceof QueryException && in_array($e->getCode(), ['23505', '23514', '23503', '40001', '40P01', '55P03'], true)) {
                $msg = match ($e->getCode()) {
                    '55P03' => 'This item is being billed at another counter right now. Please retry in a moment.',
                    '23505' => 'This record already exists (duplicate).',
                    '23514' => 'The values are not allowed (check weights, amounts or stock).',
                    '23503' => 'This record is linked to other data.',
                    default => 'Another user changed this at the same time. Please retry.',
                };
                report($e);

                return response()->json(['message' => $msg, 'code' => 'conflict', 'request_id' => $rid], 409);
            }
            report($e);

            return response()->json(['message' => config('app.debug') ? $e->getMessage() : 'Something went wrong. Reference: '.$rid, 'code' => 'server_error', 'request_id' => $rid], 500);
        });
    })->create();
