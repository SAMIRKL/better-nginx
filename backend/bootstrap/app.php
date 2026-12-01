<?php

use App\Http\Middleware\PanelSecurityHeaders;
use App\Services\ActionRefused;
use App\Services\Agent\AgentException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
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
        // Sanctum SPA mode: session cookie + csrf for the panel frontend
        $middleware->statefulApi();
        // in "custom domain" mode nginx proxies to us from loopback
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        $middleware->append(PanelSecurityHeaders::class);
        // file contents and PEM blocks have to arrive byte for byte (trailing newline included)
        $middleware->trimStrings(except: ['content', 'custom_config', 'custom_directives', 'certificate', 'private_key', 'chain']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return bn_error_response(401, [], 'Unauthenticated');
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                return bn_error_response(429, ['retry_after' => $e->getHeaders()['Retry-After'] ?? null], 'Too many requests, slow down a bit');
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                $message = $e->getPrevious() instanceof ModelNotFoundException ? 'Record not found' : 'Not found';
                return bn_error_response(404, [], $message);
            }
        });

        // agent problems are expected (agent stopped, op refused...) so show them properly
        $exceptions->render(function (ActionRefused $e, Request $request) {
            if ($request->is('api/*')) {
                return bn_error_response(422, [], $e->getMessage());
            }
        });

        $exceptions->render(function (AgentException $e, Request $request) {
            if ($request->is('api/*')) {
                $status = $e->errorCode === 'agent_unavailable' ? 503 : 422;
                return bn_error_response($status, ['code' => $e->errorCode, 'details' => $e->details], $e->getMessage());
            }
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($request->is('api/*') && ! method_exists($e, 'getResponse')) {
                return bn_error_response($e->getStatusCode(), [], $e->getMessage() ?: 'Error');
            }
        });
    })->create();
