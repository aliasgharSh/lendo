<?php

namespace App\Http\Controllers\Wallet;

use App\Http\Controllers\Controller;
use App\Http\Requests\DepositRequest;
use App\Http\Requests\WithdrawRequest;
use App\Http\Resources\WalletResource;
use App\Http\Resources\WalletTransactionResource;
use App\Models\Wallet;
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
    public function show(Request $request, $uuid)
    {
        $merchant = $request->user();

        $wallet = $this->walletService->show($merchant, $uuid);

        return $this->successResponse(
            'Wallet information retrieved successfully.',
            new WalletResource($wallet)
        );
    }

    public function deposit(DepositRequest $request, string $uuid)
    {
        $merchant = $request->user();

        $key = $request->header('Idempotency-Key');

        $wallet = $this->walletService->deposit($merchant, $uuid, $request->validated('amount'), $key);

        return $this->successResponse(
            'Deposit successful.',
            new WalletResource($wallet)
        );
    }

    public function withdraw(WithdrawRequest $request, $uuid)
    {
        $merchant = $request->user();
        $key = $request->header('Idempotency-Key');
        try {
            $wallet = $this->walletService->withdraw($merchant, $uuid, $request->validated('amount'), $key);
            return $this->successResponse('Withdrawal successful.', new WalletResource($wallet));
        } catch (RuntimeException $ex) {
            return $this->errorResponse("Insufficient balance", 400);
        }
    }

    public function transactions(Request $request, $uuid)
    {
        $merchant=$request->user();
        $transactions=$this->walletService->transactions($merchant,$uuid);
        if ($transactions === false) {
            return $this->successResponse("No transactions found.");
        }
        return $this->successResponse(
            'Transactions retrieved successfully',
            WalletTransactionResource::collection($transactions)
        );
    }
}
