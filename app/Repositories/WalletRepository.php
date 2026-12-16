<?php

namespace App\Repositories;

use App\Enums\TransactionType;
use App\Models\Customer;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class WalletRepository
{
    public function findForCustomer(Customer $customer): ?Wallet
    {
        return $customer->wallet;
    }

    public function firstOrCreateForCustomer(Customer $customer): Wallet
    {
        return $customer->wallet()->firstOrCreate([], ['balance' => 0]);
    }

    public function lockForUpdate(Wallet $wallet): Wallet
    {
        return Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
    }

    public function updateBalance(Wallet $wallet, int $balance): bool
    {
        return $wallet->update(['balance' => $balance]);
    }

    public function findTransactionByIdempotencyKey(Wallet $wallet, string $key): ?WalletTransaction
    {
        return $wallet->transactions()->where('idempotency_key', $key)->first();
    }

    public function createTransaction(
        Wallet $wallet,
        TransactionType $type,
        int $amount,
        int $fee,
        ?int $feeSettingId,
        int $beforeBalance,
        int $afterBalance,
        string $key
    ): WalletTransaction {
        return $wallet->transactions()->create([
            'type'            => $type,
            'amount'          => $amount,
            'fee'             => $fee,
            'fee_setting_id'  => $feeSettingId,
            'before_balance'  => $beforeBalance,
            'after_balance'   => $afterBalance,
            'idempotency_key' => $key,
        ]);
    }

    public function paginateTransactions(Wallet $wallet, int $perPage = 15): LengthAwarePaginator
    {
        return $wallet->transactions()->latest()->paginate($perPage);
    }

    public function transaction(callable $callback)
    {
        return DB::transaction($callback);
    }
}
