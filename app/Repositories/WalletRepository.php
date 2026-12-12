<?php

namespace App\Repositories;

use App\Enums\TransactionType;
use App\Models\Customer;
use App\Models\Merchant;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Pagination\LengthAwarePaginator;


class WalletRepository
{
    public function findCustomerbyMerchant(Merchant $merchant, string $uuid): Customer
    {
        return $merchant->customers()->where('uuid', $uuid)->firstOrFail();
    }
    public function findByUser(Customer $customer): ?Wallet
    {
        return $customer->wallet;
    }

    public function create(User $user): Wallet
    {
        return $user->wallet()->create([
            'balance' => 0,
        ]);
    }
    public function firstOrCreateForUser(Customer $customer): Wallet
    {
        return $customer->wallet()->firstOrCreate([], ['balance' => 0]);
    }

    public function lockForUpdateWallet(Wallet $wallet): Wallet
    {
        return Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
    }

    public function findTransactionByKey(Wallet $wallet, string $key): ?WalletTransaction
    {
        return $wallet->transactions()->where('idempotency_key', $key)->first();
    }

    public function updateBalance(Wallet $wallet, int $balance)
    {
        return $wallet->update(['balance' => $balance,]);
    }

    public function createTransaction(Wallet $wallet, TransactionType $type , int $amount, int $beforeBalance, int $afterBalance, string $key)
    {
        return $wallet->transactions()->create([
            'type' => $type->value,
            'amount' => $amount,
            'before_balance' => $beforeBalance,
            'after_balance' => $afterBalance,
            'idempotency_key' => $key,
        ]);
    }

    public function findForUserLocked(Customer $customer): Wallet
    {
        return $customer->wallet()->lockForUpdate()->firstOrFail();
    }

    public function transaction(callable $callback)
    {
        return DB::transaction($callback);
    }

    public function paginateTransactions(Wallet $wallet,int $perPage = 15): LengthAwarePaginator
    {
        return $wallet->transactions()->latest()->paginate($perPage);
    }
}
