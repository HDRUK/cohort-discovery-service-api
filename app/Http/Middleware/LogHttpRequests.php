<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class LogHttpRequests
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if (in_array(self::class, $request->route()?->excludedMiddleware() ?? [], true)) {
            return $response;
        }

        Log::info('Incoming Request', [
            'method' => $request->method(),
            'uri' => $request->getRequestUri(),
            'ip' => $request->ip(),
            'body' => $request->all(),
        ]);

        return $response;
    }
}
