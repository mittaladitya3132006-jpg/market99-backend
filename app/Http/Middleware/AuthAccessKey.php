<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthAccessKey
{
    public function handle(Request $request, Closure $next)
    {
        $key = $request->header('X-Access-Key');

        if (!$key) {
            return response()->json([
                'success' => false,
                'message' => 'Missing X-Access-Key header'
            ], 401);
        }

        $valid = DB::connection('sqlsrv')
            ->table('api_configs')
            ->where('access_key', $key)
            ->where('is_active', 1)
            ->exists();

        if (!$valid) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or inactive API key'
            ], 401);
        }

        return $next($request);
    }
}