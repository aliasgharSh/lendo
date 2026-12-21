<?php

namespace App\Services;

use App\DTOs\WithdrawalResult;
use App\Enums\ChargeType;
use App\Enums\TransactionType;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\InvalidAmountException;
use App\Models\Merchant;
use App\Models\Wallet;
use App\Repositories\CustomerRepository;
use App\Repositories\WalletRepository;
use App\Repositories\WalletTransactionChargeRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as PaginationLengthAwarePaginator;

class WalletService
{
    public function __construct(
        private readonly CustomerRepository $customerRepository,
        private readonly WalletRepository $walletRepository,
        private readonly WalletTransactionChargeRepository $chargeRepository,
        private readonly WalletIdempotencyGuard $idempotencyGuard,
        private readonly FeeCalculator $feeCalculator
    ) {}

    //-----------------------------------------------<show>-----------------------------------------------

    public function show(Merchant $merchant, string $uuid): Wallet
    {
        $customer = $this->customerRepository->findByMerchantAndUuid($merchant, $uuid);

        return $this->walletRepository->findForCustomer($customer)
            ?? new Wallet(['balance' => 0]);
    }

    //-----------------------------------------------<deposit>-----------------------------------------------

    public function deposit(
        Merchant $merchant,
        string $uuid,
        int $amount,
        string $idempotencyKey
    ): Wallet {
        $this->assertPositiveAmount($amount);

        $customer = $this->customerRepository->findByMerchantAndUuid($merchant, $uuid);

        return $this->walletRepository->transaction(function () use (
            $customer,
            $amount,
            $idempotencyKey
        ) {
            $wallet = $this->walletRepository->firstOrCreateForCustomer($customer);

            $wallet = $this->walletRepository->lockForUpdate($wallet);

            if ($this->idempotencyGuard->check(
                $wallet,
                $idempotencyKey,
                $amount,
                TransactionType::DEPOSIT
            )) {
                return $wallet;
            }

            $beforeBalance = $wallet->balance;
            $afterBalance = $beforeBalance + $amount;

            $this->walletRepository->updateBalance($wallet, $afterBalance);

            $this->walletRepository->createTransaction(
                wallet: $wallet,
                type: TransactionType::DEPOSIT,
                amount: $amount,
                beforeBalance: $beforeBalance,
                afterBalance: $afterBalance,
                key: $idempotencyKey
            );

            return $wallet;
        });
    }

    //-----------------------------------------------<withdraw>-----------------------------------------------
    public function withdraw(Merchant $merchant, string $uuid, int $amount, string $idempotencyKey): WithdrawalResult
    {
        $this->assertPositiveAmount($amount);

        $customer = $this->customerRepository->findByMerchantAndUuid($merchant, $uuid);

        return $this->walletRepository->transaction(function () use (
            $merchant,
            $customer,
            $amount,
            $idempotencyKey
        ) {
            $wallet = $this->walletRepository->findForCustomer($customer);

            if ($wallet === null) {
                throw new InsufficientBalanceException('Insufficient balance.');
            }

            $wallet = $this->walletRepository->lockForUpdate($wallet);

            if ($this->idempotencyGuard->check(
                $wallet,
                $idempotencyKey,
                $amount,
                TransactionType::WITHDRAWAL
            )) {
                // باید تراکنش قبلی و کارمزد ثبت‌شده آن بازیابی شود.
                $previousTransaction = $this->walletRepository
                    ->findTransactionByIdempotencyKey($wallet, $idempotencyKey);

                $previousFee = $previousTransaction->charges()
                    ->where('type', ChargeType::Fee)
                    ->sum('amount');

                return new WithdrawalResult(
                    wallet: $wallet,
                    requestedAmount: (int) $previousTransaction->amount,
                    fee: (int) $previousFee,
                    remainingBalance: (int) $previousTransaction->after_balance,
                );
            }

            // تنظیم کارمزد مخصوص withdrawal همین merchant
            $feeSetting = $merchant->activeFeeSettingFor(TransactionType::WITHDRAWAL);

            // مبلغ کل = مبلغ درخواستی + کارمزد
            $totalAmount = $this->feeCalculator->calculator($feeSetting, $amount);
            $fee = $totalAmount - $amount;

            $beforeBalance = $wallet->balance;

            if ($totalAmount > $beforeBalance) {
                throw new InsufficientBalanceException('Insufficient balance.');
            }

            $afterBalance = $beforeBalance - $totalAmount;

            $this->walletRepository->updateBalance($wallet, $afterBalance);

            $transaction = $this->walletRepository->createTransaction(
                wallet: $wallet,
                type: TransactionType::WITHDRAWAL,
                amount: $amount, // مبلغ درخواستی مشتری، بدون کارمزد
                beforeBalance: $beforeBalance,
                afterBalance: $afterBalance,
                key: $idempotencyKey
            );

            if ($fee > 0) {
                $this->chargeRepository->create(
                    transaction: $transaction,
                    type: ChargeType::Fee,
                    amount: $fee,
                    feeSettingId: $feeSetting?->id
                );
            }

            return new WithdrawalResult(
                wallet: $wallet,
                requestedAmount: $amount,
                fee: $fee,
                remainingBalance: $afterBalance,
            );
        });
    }

    //-----------------------------------------------<transactions>-----------------------------------------------

    public function transactions(
        Merchant $merchant,
        string $uuid,
        int $perPage = 15
    ): LengthAwarePaginator {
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

    //-----------------------------------------------<assertPositiveAmount>-----------------------------------------------

    private function assertPositiveAmount(int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidAmountException('Amount must be greater than zero.');
        }
    }
}
