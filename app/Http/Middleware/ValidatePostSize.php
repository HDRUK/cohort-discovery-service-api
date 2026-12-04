<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\ValidatePostSize as Middleware;

class ValidatePostSize extends Middleware
{
    private const VOCABULARY_FILE_UPLOAD = 'api/v1/admin/omop/vocabulary-versions/*/files/*';

    public function handle($request, Closure $next)
    {
        if ($request->isMethod('PUT') && $request->is(self::VOCABULARY_FILE_UPLOAD)) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
