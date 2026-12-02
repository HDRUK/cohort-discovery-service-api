<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class LogHttpRequests
{
    protected static array $except = [];

    public static function except(array $paths): void
    {
        static::$except = $paths;
    }

    public function handle(Request $request, Closure $next)
    {
        if (! $request->is(...static::$except)) {
            Log::info('Incoming Request', [
                'method' => $request->method(),
                'uri' => $request->getRequestUri(),
                'ip' => $request->ip(),
                'body' => $request->all(),
            ]);
        }

        return $next($request);
    }
}
