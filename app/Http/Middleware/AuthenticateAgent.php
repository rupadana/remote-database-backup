<?php

namespace App\Http\Middleware;

use App\Models\Database;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Resolves the agent's bearer token to its database (request attribute "database"). */
class AuthenticateAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        $database = Database::findByAgentToken($request->bearerToken());

        if (! $database) {
            return response()->json(['message' => 'Token agent tidak valid atau sudah dicabut.'], 401);
        }

        if (! $database->isAgent()) {
            return response()->json(['message' => 'Database ini tidak diatur sebagai tipe Agent.'], 409);
        }

        $request->attributes->set('database', $database);

        return $next($request);
    }
}
