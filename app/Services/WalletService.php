<?php

namespace App\Services;

use RuntimeException;
use App\Exceptions\IdempotencyConflictException;
use App\Models\Merchant;
use App\Models\Wallet;
use App\Repositories\WalletRepository;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Enums\TransactionType;

class WalletService
{
    public function __construct(
        private WalletRepository $walletRepository
    ) {}
    //-------------------------------------------------<show>-------------------------------------------------
    public function show(Merchant $merchant, string $uuid): ?Wallet
    {
        $customer = $this->walletRepository->findCustomerbyMerchant($merchant, $uuid);
        return $customer->wallet;
    }
    //-------------------------------------------------<deposit>-------------------------------------------------
    public function deposit(Merchant $merchant, string $uuid, int $amount, string $key): Wallet
    {
        if ($amount <= 0) {
            throw new RuntimeException("Amount must be greater than zero");
        }
        $customer = $this->walletRepository->findCustomerbyMerchant($merchant, $uuid);

        return $this->walletRepository->transaction(function () use ($key, $customer, $amount) {

            $wallet = $this->walletRepository->firstOrCreateForUser($customer);

            $wallet = $this->walletRepository->lockForUpdateWallet($wallet);

            $existing = $this->walletRepository->findTransactionByKey($wallet, $key);

            if ($existing) {
                if ($existing->amount !== $amount || $existing->type !== TransactionType::DEPOSIT) {
                    throw new IdempotencyConflictException();
                }

                return $wallet;
            }

            $beforeBalance = $wallet->balance;
            $afterBalance = $beforeBalance + $amount;

            $this->walletRepository->updateBalance($wallet, $afterBalance);

            $this->walletRepository->createTransaction($wallet, TransactionType::DEPOSIT, $amount, $beforeBalance, $afterBalance, $key);

            return $wallet;
        });
    }
    //-------------------------------------------------------------------<withdraw>-------------------------------------------------------------------
    public function withdraw(Merchant $merchant, string $uuid, int $amount, string $key): ?Wallet
    {
        $customer = $this->walletRepository->findCustomerbyMerchant($merchant, $uuid);

        $walletExisting = $this->walletRepository->findByUser($customer);
        if (! $walletExisting) {
            throw new RuntimeException("Insufficient balance.");
        }
        if ($amount <= 0) {
            throw new RuntimeException('Amount must be greater than zero.');
        }
        return $this->walletRepository->transaction(function () use ($customer, $amount, $key) {
            $wallet = $this->walletRepository->findForUserLocked($customer);
            $existing = $this->walletRepository->findTransactionByKey($wallet, $key);

            if ($existing) {
                if ($existing->amount !== $amount || $existing->type !== TransactionType::WITHDRAWAL) {
                    throw new IdempotencyConflictException();
                }
                return $wallet;
            }

            $beforeBalance = $wallet->balance;

            if ($amount > $beforeBalance) {
                throw new RuntimeException('Insufficient balance.');
            }

            $afterBalance = $beforeBalance - $amount;
            $this->walletRepository->updateBalance($wallet, $afterBalance);
            $this->walletRepository->createTransaction($wallet, TransactionType::WITHDRAWAL, $amount, $beforeBalance, $afterBalance, $key);
            return $wallet;
        });
    }
    //-------------------------------------------------------------------<transactions>-------------------------------------------------------------------
    public function transactions(Merchant $merchant, string $uuid): LengthAwarePaginator|false
    {
        $customer = $this->walletRepository->findCustomerbyMerchant($merchant, $uuid);
        $wallet = $this->walletRepository->findByUser($customer);
        if (!$wallet) {
            return false;
        }
        return $this->walletRepository->paginateTransactions($wallet, 15);
    }
}
