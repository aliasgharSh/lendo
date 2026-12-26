<?php

namespace App\Services;

use App\DTOs\TransferResult;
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
use Illuminate\Validation\ValidationException;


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

    public function transactions(Merchant $merchant, string $uuid, int $perPage = 15): LengthAwarePaginator
    {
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

    //-----------------------------------------------<transfer>-----------------------------------------------

    public function transfer(Merchant $merchant, string $uuid, string $recipientUuid, int $amount, string $idempotencyKey): TransferResult
    {

        $this->assertPositiveAmount($amount);

        if ($uuid === $recipientUuid) {
            throw ValidationException::withMessages([
                'recipient_uuid' => 'You cannot transfer money to yourself.',
            ]);
        }

        $sender = $this->customerRepository->findByMerchantAndUuid($merchant, $uuid);

        return $this->walletRepository->transaction(function () use ($merchant, $sender, $recipientUuid, $amount, $idempotencyKey) {
            // Find or create recipient
            $recipient = $this->customerRepository->firstOrCreateByMerchantAndUuid($merchant, $recipientUuid);

            // Find sender wallet
            $senderWallet = $this->walletRepository->findForCustomer($sender);

            if ($senderWallet === null) {
                throw new InsufficientBalanceException('Insufficient balance.');
            }

            // Create recipient wallet if it doesn't exist
            $recipientWallet = $this->walletRepository->firstOrCreateForCustomer($recipient);

            // Lock wallets in a consistent order
            if ($senderWallet->id < $recipientWallet->id) {
                $senderWallet = $this->walletRepository->lockForUpdate($senderWallet);
                $recipientWallet = $this->walletRepository->lockForUpdate($recipientWallet);
            } else {
                $recipientWallet = $this->walletRepository->lockForUpdate($recipientWallet);
                $senderWallet = $this->walletRepository->lockForUpdate($senderWallet);
            }

            // Check idempotency
            if ($this->idempotencyGuard->check(
                $senderWallet,
                $idempotencyKey,
                $amount,
                TransactionType::TRANSFER_OUT
            )) {
                $previousTransaction = $this->walletRepository->findTransactionByIdempotencyKey($senderWallet, $idempotencyKey);

                $recipientTransaction = $this->walletRepository->findTransactionByIdempotencyKey($recipientWallet, $idempotencyKey);

                $previousFee = $previousTransaction->charges()->where('type', ChargeType::Fee)->sum('amount');

                return new TransferResult(
                    senderWallet: $senderWallet,
                    recipientWallet: $recipientWallet,
                    requestedAmount: (int) $previousTransaction->amount,
                    fee: (int) $previousFee,
                    senderRemainingBalance: (int) $previousTransaction->after_balance,
                    recipientRemainingBalance: (int) $recipientTransaction->after_balance,
                );
            }

            // Calculate transfer fee
            $feeSetting = $merchant->activeFeeSettingFor(TransactionType::TRANSFER);

            $totalAmount = $this->feeCalculator->calculator($feeSetting, $amount);

            $fee = $totalAmount - $amount;

            // Check sender balance
            $senderBeforeBalance = $senderWallet->balance;

            if ($totalAmount > $senderBeforeBalance) {
                throw new InsufficientBalanceException('Insufficient balance.');
            }

            // Calculate balances
            $senderAfterBalance = $senderBeforeBalance - $totalAmount;

            $recipientBeforeBalance = $recipientWallet->balance;

            $recipientAfterBalance = $recipientBeforeBalance + $amount;

            // Update sender balance
            $this->walletRepository->updateBalance(
                $senderWallet,
                $senderAfterBalance
            );

            // Update recipient balance
            $this->walletRepository->updateBalance(
                $recipientWallet,
                $recipientAfterBalance
            );

            // Create sender transaction
            $senderTransaction = $this->walletRepository->createTransaction(
                wallet: $senderWallet,
                type: TransactionType::TRANSFER_OUT,
                amount: $amount,
                beforeBalance: $senderBeforeBalance,
                afterBalance: $senderAfterBalance,
                key: $idempotencyKey
            );

            // Create recipient transaction
            $recipientTransaction = $this->walletRepository->createTransaction(
                wallet: $recipientWallet,
                type: TransactionType::TRANSFER_IN,
                amount: $amount,
                beforeBalance: $recipientBeforeBalance,
                afterBalance: $recipientAfterBalance,
                key: $idempotencyKey
            );

            // Save transfer fee
            if ($fee > 0) {
                $this->chargeRepository->create(
                    transaction: $senderTransaction,
                    type: ChargeType::Fee,
                    amount: $fee,
                    feeSettingId: $feeSetting?->id
                );
            }

            return new TransferResult(
                senderWallet: $senderWallet,
                recipientWallet: $recipientWallet,
                requestedAmount: $amount,
                fee: $fee,
                senderRemainingBalance: $senderAfterBalance,
                recipientRemainingBalance: $recipientAfterBalance,
            );
        });
    }
}
