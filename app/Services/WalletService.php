<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\InvalidAmountException;
use App\Exceptions\WalletNotFoundException;
use App\Models\Merchant;
use App\Models\Wallet;
use App\Repositories\CustomerRepository;
use App\Repositories\WalletRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as PaginationLengthAwarePaginator;

class WalletService
{
    public function __construct(
        private readonly CustomerRepository $customerRepository,
        private readonly WalletRepository $walletRepository,
        private readonly WalletIdempotencyGuard $idempotencyGuard,
    ) {}

    public function show(Merchant $merchant, string $uuid): Wallet
    {
        $customer = $this->customerRepository->findByMerchantAndUuid($merchant, $uuid);

        return $this->walletRepository->findForCustomer($customer) ?? new Wallet(['balance' => 0]);
    }
    //-----------------------------------------------<deposit>-----------------------------------------------
    public function deposit(Merchant $merchant, string $uuid, int $amount, string $idempotencyKey): Wallet
    {
        $this->assertPositiveAmount($amount);

        $customer = $this->customerRepository->findByMerchantAndUuid($merchant, $uuid);

        return $this->walletRepository->transaction(function () use ($customer, $amount, $idempotencyKey) {
            //
            $wallet = $this->walletRepository->firstOrCreateForCustomer($customer);
            $wallet = $this->walletRepository->lockForUpdate($wallet);

            if ($this->idempotencyGuard->check($wallet, $idempotencyKey, $amount, TransactionType::DEPOSIT)) {
                return $wallet;
            }

            $beforeBalance = $wallet->balance;
            $afterBalance = $beforeBalance + $amount;

            $this->walletRepository->updateBalance($wallet, $afterBalance);
            $this->walletRepository->createTransaction(
                $wallet,
                TransactionType::DEPOSIT,
                $amount,
                $beforeBalance,
                $afterBalance,
                $idempotencyKey
            );

            return $wallet;
        });
    }

    public function withdraw(Merchant $merchant, string $uuid, int $amount, string $idempotencyKey): Wallet
    {
        $this->assertPositiveAmount($amount);

        $customer = $this->customerRepository->findByMerchantAndUuid($merchant, $uuid);

        return $this->walletRepository->transaction(function () use ($customer, $amount, $idempotencyKey) {
            $wallet = $this->walletRepository->findForCustomer($customer);

            // withdraw هرگز wallet نمی‌سازد؛ نبودنش یعنی موجودی صفر
            if ($wallet === null) {
                throw new InsufficientBalanceException('Insufficient balance.');
            }

            $wallet = $this->walletRepository->lockForUpdate($wallet);

            if ($this->idempotencyGuard->check($wallet, $idempotencyKey, $amount, TransactionType::WITHDRAWAL)) {
                return $wallet;
            }

            $beforeBalance = $wallet->balance;

            if ($amount > $beforeBalance) {
                throw new InsufficientBalanceException('Insufficient balance.');
            }

            $afterBalance = $beforeBalance - $amount;

            $this->walletRepository->updateBalance($wallet, $afterBalance);
            $this->walletRepository->createTransaction(
                $wallet,
                TransactionType::WITHDRAWAL,
                $amount,
                $beforeBalance,
                $afterBalance,
                $idempotencyKey
            );

            return $wallet;
        });
    }

    public function transactions(Merchant $merchant,string $uuid,int $perPage = 15): LengthAwarePaginator {
        $customer = $this->customerRepository->findByMerchantAndUuid($merchant, $uuid);

        $wallet = $this->walletRepository->findForCustomer($customer);

        if ($wallet === null) {
            return new PaginationLengthAwarePaginator(
                collect(),
                0,
                $perPage
            );
        }

        return $this->walletRepository->paginateTransactions($wallet, $perPage);
    }

    private function assertPositiveAmount(int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidAmountException('Amount must be greater than zero.');
        }
    }
}
