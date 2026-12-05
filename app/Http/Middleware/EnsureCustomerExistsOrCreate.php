<?php

namespace App\Http\Middleware;

use Illuminate\Support\Str;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerExistsOrCreate
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $merchant = $request->user();
        $uuid = $request->route('uuid');
        if (! Str::isUuid($uuid)) {
            return response()->json([
                'success' => false,
                'message' => 'The UUID format is incorrect.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $merchant->customers()->firstOrCreate([
            'uuid' => $uuid,
        ]);

        return $next($request);
    }
}
