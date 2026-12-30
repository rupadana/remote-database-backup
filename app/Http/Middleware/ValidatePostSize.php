<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\ValidatePostSize as Middleware;

/**
 * Agent uploads are raw PUT bodies streamed to disk, so post_max_size does
 * not apply to them; Laravel's check would reject every dump above it.
 */
class ValidatePostSize extends Middleware
{
    public function handle($request, Closure $next)
    {
        if ($request->isMethod('PUT') && $request->is('api/agent/backups')) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
