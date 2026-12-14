<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Exceptions\IdempotencyConflictException;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Repositories\WalletRepository;

class WalletIdempotencyGuard
{
    public function __construct(
        private readonly WalletRepository $walletRepository
    ) {}

    /**
     * If the key has already been used with the same parameters, it returns the same transaction.
     * It throws an error if used with different parameters.
     * If the key is new, it returns null.
     *
     * @throws IdempotencyConflictException
     */
    public function check(Wallet $wallet, string $key, int $amount, TransactionType $type): ?WalletTransaction
    {
        $existing = $this->walletRepository->findTransactionByIdempotencyKey($wallet, $key);

        if ($existing === null) {
            return null;
        }

        if ($existing->amount !== $amount || $existing->type !== $type) {
            throw new IdempotencyConflictException();
        }

        return $existing;
    }
}
