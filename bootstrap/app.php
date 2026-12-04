<?php

use Illuminate\Http\Request;
use App\Http\Middleware\AuditRequests;
use App\Http\Middleware\CollectionHostBasicAuth;
use App\Http\Middleware\DecodeJwt;
use App\Http\Middleware\LogHttpRequests;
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
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'decode.jwt' => DecodeJwt::class,
            // 'client_basic_auth' => CollectionHostBasicAuth::class,
        ]);
        $middleware->api(prepend: [LogHttpRequests::class, AuditRequests::class]);
        $middleware->web(prepend: [LogHttpRequests::class, AuditRequests::class]);
        $middleware->replace(\Illuminate\Http\Middleware\ValidatePostSize::class, \App\Http\Middleware\ValidatePostSize::class);
        $middleware->append(\App\Http\Middleware\ProfileRequest::class);
        //$middleware->append(\Hdruk\LaravelPluginCore\Middleware\InjectPlugins::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $e) {
            return true;
        });
    })->create();
