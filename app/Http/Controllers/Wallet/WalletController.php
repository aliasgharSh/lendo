<?php

namespace App\Http\Controllers\Wallet;

use App\Http\Controllers\Controller;
use App\Http\Requests\DepositRequest;
use App\Http\Requests\WithdrawRequest;
use App\Http\Resources\WalletResource;
use App\Http\Resources\WalletTransactionResource;
use App\Services\WalletService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly WalletService $walletService,
    ) {}

    public function show(Request $request, string $uuid): JsonResponse
    {
        $wallet = $this->walletService->show($request->user(), $uuid);

        return $this->successResponse('Wallet information retrieved successfully.', new WalletResource($wallet));
    }

    public function deposit(DepositRequest $request, string $uuid): JsonResponse
    {
        $wallet = $this->walletService->deposit(
            merchant: $request->user(),
            uuid: $uuid,
            amount: (int) $request->validated('amount'),
            idempotencyKey: $request->header('Idempotency-Key'),
        );

        return $this->successResponse('Deposit processed successfully.', new WalletResource($wallet));
    }

    public function withdraw(WithdrawRequest $request, string $uuid): JsonResponse
    {
        $wallet = $this->walletService->withdraw(
            merchant: $request->user(),
            uuid: $uuid,
            amount: (int) $request->validated('amount'),
            idempotencyKey: $request->header('Idempotency-Key'),
        );

        return $this->successResponse('Withdrawal processed successfully.', new WalletResource($wallet));
    }

    public function transactions(Request $request, string $uuid): JsonResponse
    {
        $transactions = $this->walletService->transactions(
            merchant: $request->user(),
            uuid: $uuid,
            perPage: (int) $request->query('per_page', 15),
        );

        if ($transactions->isEmpty()) {
            return $this->successResponse(
                'No transactions found.',
                WalletTransactionResource::collection($transactions),
            );
        }

        return $this->successResponse(
            'Transactions retrieved successfully',
            WalletTransactionResource::collection($transactions)
        );
    }
}
