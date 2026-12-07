<?php

namespace App\Http\Middleware;

use App\Services\CustomerService;
use App\Traits\ApiResponse;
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
    public function __construct(
        private CustomerService $customerService
    ) {}
    public function handle(Request $request, Closure $next): Response
    {
        $merchant = $request->user();
        $uuid = $request->route('uuid');
        if (! $uuid || ! Str::isUuid($uuid)) {
            return response()->json([
                'success' => false,
                'message' => 'Providing a valid UUID is mandatory.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $customer = $this->customerService->findOrCreate($merchant,$uuid);
        $request->attributes->set('customer', $customer);

        return $next($request);
    }
}
