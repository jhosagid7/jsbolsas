<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureValidSyncToken
{
    /**
     * Validate X-Sync-Token (or Bearer / sync_token) using constant-time comparison.
     */
    public function handle(Request $request, Closure $next, string $channel = 'pos'): Response
    {
        if ($channel === 'cloud') {
            $expectedToken = trim((string) (config('services.cloud_sync.token') ?: ''));
        } else {
            $expectedToken = trim((string) (config('services.pos_sync.token') ?: config('services.cloud_sync.token') ?: ''));
        }

        if ($expectedToken === '') {
            return response()->json([
                'success' => false,
                'message' => 'Sync token is not configured on this server.',
            ], 500);
        }

        $providedToken = $request->header('X-Sync-Token')
            ?: $request->bearerToken()
            ?: $request->input('sync_token');

        if (!is_string($providedToken) || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: Invalid sync token.',
            ], 401);
        }

        return $next($request);
    }
}
