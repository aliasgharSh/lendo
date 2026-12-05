<?php

namespace App\Http\Controllers\Wallet;

use App\Http\Controllers\Controller;
use App\Http\Requests\DepositRequest;
use App\Http\Requests\WithdrawRequest;
use App\Http\Resources\WalletResource;
use App\Http\Resources\WalletTransactionResource;
use App\Repositories\WalletRepository;
use App\Services\WalletService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use RuntimeException;

class WalletController extends Controller
{
    use ApiResponse;

    public function __construct(
        private WalletService $walletService,
        private WalletRepository $walletRepository
    ) {}

    // Display the user's wallet information
    public function show(Request $request)
    {
        return $request->user();
        // $wallet = $this->walletRepository->findByUser($request->user());

        // return $this->successResponse(
        //     'Wallet information retrieved successfully.',
        //     $wallet ? new WalletResource($wallet) : ['balance' => 0]
        // );
    }

    public function deposit(DepositRequest $request)
    {
        $key = $request->header('Idempotency-Key');
        $wallet = $this->walletService->deposit($request->user(), $request->validated('amount'), $key);
        return $this->successResponse('Deposit successful.', new WalletResource($wallet));
    }

    public function withdraw(WithdrawRequest $request)
    {
        $key = $request->header('Idempotency-Key');
        try {
            $wallet = $this->walletService->withdraw($request->user(), $request->validated('amount'), $key);
            return $this->successResponse('Withdrawal successful.', new WalletResource($wallet));
        } catch (RuntimeException $ex) {
            return $this->errorResponse("Insufficient balance", 400 );
        }
    }

    public function transactions(Request $request)
    {
        $wallet = $this->walletRepository->findByUser($request->user());

        if (!$wallet) {
            return $this->successResponse("No transactions found.");
        }

        $transactions = $wallet->transactions;

        return $this->successResponse(
            'Transactions retrieved successfully',
            WalletTransactionResource::collection($transactions)
        );
    }
}
