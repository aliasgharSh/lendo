<?php

namespace Tests\Unit\Service;

use App\Enums\FeeType;
use App\Enums\TransactionType;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\InvalidAmountException;
use Tests\TestCase;
use App\Models\Merchant;
use App\Models\MerchantFeeSetting;
use App\Models\Wallet;
use App\Models\Customer;
use App\Models\WalletTransaction;
use App\Services\FeeCalculator;
use App\Services\WalletIdempotencyGuard;
use App\Services\WalletService;
use App\Repositories\CustomerRepository;
use App\Repositories\WalletRepository;
use Illuminate\Pagination\LengthAwarePaginator;

class WalletServiceTest extends TestCase
{
    private string $uuid;
    private string $key;
    private Merchant $merchant;
    private Wallet $wallet;
    private Customer $customer;
    private CustomerRepository $customerRepositoryMock;
    private WalletRepository $repositoryMock;
    private WalletService $walletService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->uuid = '4d8f2a61-c7b3-49e5-a014-9f6b2d8c7350';
        $this->key = '550e8400-e29b-41d4-a716-446655440000';

        $this->merchant = new Merchant();
        // جلوگیری از lazy load و رفتن به دیتابیس؛ پیش‌فرض: بدون کارمزد
        $this->merchant->setRelation('activeFeeSetting', null);

        $this->customer = new Customer();

        $this->wallet = new Wallet();
        $this->wallet->balance = 1000;

        $this->customerRepositoryMock = $this->createMock(CustomerRepository::class);
        $this->repositoryMock = $this->createMock(WalletRepository::class);

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->walletService = new WalletService(
            $this->customerRepositoryMock,
            $this->repositoryMock,
            new WalletIdempotencyGuard($this->repositoryMock),
            new FeeCalculator()
        );
    }

    private function setFeeSetting(FeeType $type, float|int $value, bool $active = true): MerchantFeeSetting
    {
        $setting = (new MerchantFeeSetting())->forceFill([
            'type' => $type,
            'value' => $value,
            'is_active' => $active,
        ]);
        $setting->id = 7;

        $this->merchant->setRelation('activeFeeSetting', $setting);

        return $setting;
    }

    private function existingTransaction(int $amount, TransactionType $type): WalletTransaction
    {
        $existing = new WalletTransaction();
        $existing->amount = $amount;
        $existing->type = $type;

        return $existing;
    }

    private function expectCustomerLookup(): void
    {
        $this->customerRepositoryMock
            ->expects($this->once())
            ->method('findByMerchantAndUuid')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);
    }

    //--------------------------------------------------<deposit>--------------------------------------------------
    public function test_deposit_success(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('firstOrCreateForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->with($this->wallet, $this->key)
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->once())
            ->method('updateBalance')
            ->with($this->wallet, 1500)
            ->willReturnCallback(function ($wallet, $balance) {
                $wallet->balance = $balance;
                return true;
            });

        $this->repositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with(
                $this->wallet,
                TransactionType::DEPOSIT,
                500,
                0,
                null,
                1000,
                1500,
                $this->key
            );

        $result = $this->walletService->deposit(
            $this->merchant,
            $this->uuid,
            500,
            $this->key
        );

        $this->assertSame($this->wallet, $result);
        $this->assertSame(1500, $this->wallet->balance);
    }

    public function test_deposit_fails_when_amount_is_zero(): void
    {
        $this->customerRepositoryMock->expects($this->never())->method('findByMerchantAndUuid');
        $this->repositoryMock->expects($this->never())->method('updateBalance');

        $this->expectException(InvalidAmountException::class);
        $this->expectExceptionMessage('Amount must be greater than zero');

        $this->walletService->deposit($this->merchant, $this->uuid, 0, $this->key);
    }

    public function test_deposit_fails_when_amount_is_negative(): void
    {
        $this->customerRepositoryMock->expects($this->never())->method('findByMerchantAndUuid');
        $this->repositoryMock->expects($this->never())->method('updateBalance');

        $this->expectException(InvalidAmountException::class);
        $this->expectExceptionMessage('Amount must be greater than zero');

        $this->walletService->deposit($this->merchant, $this->uuid, -50, $this->key);
    }

    public function test_deposit_does_not_duplicate_transaction(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('firstOrCreateForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->willReturn($this->existingTransaction(50, TransactionType::DEPOSIT));

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $result = $this->walletService->deposit(
            $this->merchant,
            $this->uuid,
            50,
            $this->key
        );

        $this->assertSame($this->wallet, $result);
        $this->assertSame(1000, $this->wallet->balance); // موجودی تغییر نکرده
    }

    public function test_deposit_throw_exception_when_idempotency_key_has_different_amount(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('firstOrCreateForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->willReturn($this->existingTransaction(50, TransactionType::DEPOSIT));

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $this->expectException(IdempotencyConflictException::class);
        $this->expectExceptionMessage('This Idempotency-Key was already used with different parameters.');

        $this->walletService->deposit(
            $this->merchant,
            $this->uuid,
            100,
            $this->key
        );
    }

    public function test_deposit_throw_exception_when_idempotency_key_has_different_type(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('firstOrCreateForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->willReturn($this->existingTransaction(100, TransactionType::WITHDRAWAL));

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $this->expectException(IdempotencyConflictException::class);
        $this->expectExceptionMessage('This Idempotency-Key was already used with different parameters.');

        $this->walletService->deposit(
            $this->merchant,
            $this->uuid,
            100,
            $this->key
        );
    }

    //--------------------------------------------------<withdraw>--------------------------------------------------

    public function test_withdraw_fails_when_amount_is_zero(): void
    {
        $this->customerRepositoryMock->expects($this->never())->method('findByMerchantAndUuid');
        $this->repositoryMock->expects($this->never())->method('findForCustomer');

        $this->expectException(InvalidAmountException::class);
        $this->expectExceptionMessage('Amount must be greater than zero');

        $this->walletService->withdraw($this->merchant, $this->uuid, 0, $this->key);
    }

    public function test_withdraw_fails_when_amount_is_negative(): void
    {
        $this->customerRepositoryMock->expects($this->never())->method('findByMerchantAndUuid');
        $this->repositoryMock->expects($this->never())->method('findForCustomer');

        $this->expectException(InvalidAmountException::class);
        $this->expectExceptionMessage('Amount must be greater than zero');

        $this->walletService->withdraw($this->merchant, $this->uuid, -50, $this->key);
    }

    public function test_withdraw_success(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->once())
            ->method('updateBalance')
            ->with($this->wallet, 500)
            ->willReturnCallback(function ($wallet, $balance) {
                $wallet->balance = $balance;
                return true;
            });

        $this->repositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with(
                $this->wallet,
                TransactionType::WITHDRAWAL,
                500,
                0,
                null,
                1000,
                500,
                $this->key
            );

        $result = $this->walletService->withdraw(
            $this->merchant,
            $this->uuid,
            500,
            $this->key
        );

        $this->assertSame($this->wallet, $result);
        $this->assertSame(500, $this->wallet->balance);
    }

    public function test_withdraw_with_fixed_fee_deducts_amount_plus_fee(): void
    {
        $setting = $this->setFeeSetting(FeeType::FIXED, 10);

        $this->expectCustomerLookup();

        $this->repositoryMock
            ->method('findForCustomer')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('lockForUpdate')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('findTransactionByIdempotencyKey')
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->once())
            ->method('updateBalance')
            ->with($this->wallet, 490)
            ->willReturnCallback(function ($wallet, $balance) {
                $wallet->balance = $balance;
                return true;
            });

        // amount = مبلغ درخواستی مشتری، fee = 10، feeSettingId = 7
        $this->repositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with(
                $this->wallet,
                TransactionType::WITHDRAWAL,
                500,
                10,
                $setting->id,
                1000,
                490,
                $this->key
            );

        $this->walletService->withdraw($this->merchant, $this->uuid, 500, $this->key);

        $this->assertSame(490, $this->wallet->balance);
    }

    public function test_withdraw_with_percentage_fee_deducts_amount_plus_fee(): void
    {
        $setting = $this->setFeeSetting(FeeType::PERCENTAGE, 2);

        $this->expectCustomerLookup();

        $this->repositoryMock
            ->method('findForCustomer')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('lockForUpdate')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('findTransactionByIdempotencyKey')
            ->willReturn(null);

        // 2% of 500 = 10 → total 510
        $this->repositoryMock
            ->expects($this->once())
            ->method('updateBalance')
            ->with($this->wallet, 490);

        $this->repositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with(
                $this->wallet,
                TransactionType::WITHDRAWAL,
                500,
                10,
                $setting->id,
                1000,
                490,
                $this->key
            );

        $this->walletService->withdraw($this->merchant, $this->uuid, 500, $this->key);
    }

    public function test_withdraw_ignores_inactive_fee_setting(): void
    {
        $setting = $this->setFeeSetting(FeeType::FIXED, 10, active: false);

        $this->expectCustomerLookup();

        $this->repositoryMock
            ->method('findForCustomer')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('lockForUpdate')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('findTransactionByIdempotencyKey')
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->once())
            ->method('updateBalance')
            ->with($this->wallet, 500);

        // رفتار فعلی کد: کارمزد صفر است ولی id تنظیمات غیرفعال هم ثبت می‌شود
        $this->repositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with(
                $this->wallet,
                TransactionType::WITHDRAWAL,
                500,
                0,
                $setting->id,
                1000,
                500,
                $this->key
            );

        $this->walletService->withdraw($this->merchant, $this->uuid, 500, $this->key);
    }

    public function test_withdraw_fails_when_balance_is_insufficient(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $this->expectException(InsufficientBalanceException::class);
        $this->expectExceptionMessage('Insufficient balance.');

        $this->walletService->withdraw(
            $this->merchant,
            $this->uuid,
            1100,
            $this->key
        );
    }

    public function test_withdraw_fails_when_balance_covers_amount_but_not_fee(): void
    {
        $this->setFeeSetting(FeeType::FIXED, 10);

        $this->expectCustomerLookup();

        $this->repositoryMock
            ->method('findForCustomer')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('lockForUpdate')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('findTransactionByIdempotencyKey')
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $this->expectException(InsufficientBalanceException::class);

        // موجودی 1000 = مبلغ، ولی 10 کارمزد هم لازم است
        $this->walletService->withdraw($this->merchant, $this->uuid, 1000, $this->key);
    }

    public function test_withdraw_succeeds_when_amount_equals_balance(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->once())
            ->method('updateBalance')
            ->with($this->wallet, 0)
            ->willReturnCallback(function ($wallet, $balance) {
                $wallet->balance = $balance;
                return true;
            });

        $this->repositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with(
                $this->wallet,
                TransactionType::WITHDRAWAL,
                1000,
                0,
                null,
                1000,
                0,
                $this->key
            );

        $result = $this->walletService->withdraw(
            $this->merchant,
            $this->uuid,
            1000,
            $this->key
        );

        $this->assertSame($this->wallet, $result);
        $this->assertSame(0, $this->wallet->balance);
    }

    public function test_withdraw_does_not_duplicate_transaction(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->willReturn($this->existingTransaction(500, TransactionType::WITHDRAWAL));

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $result = $this->walletService->withdraw(
            $this->merchant,
            $this->uuid,
            500,
            $this->key
        );

        $this->assertSame($this->wallet, $result);
        $this->assertSame(1000, $this->wallet->balance); // موجودی تغییر نکرده
    }

    public function test_withdraw_throws_exception_when_idempotency_key_has_different_amount(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->willReturn($this->existingTransaction(500, TransactionType::WITHDRAWAL));

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $this->expectException(IdempotencyConflictException::class);
        $this->expectExceptionMessage('This Idempotency-Key was already used with different parameters.');

        $this->walletService->withdraw(
            $this->merchant,
            $this->uuid,
            600,
            $this->key
        );
    }

    public function test_withdraw_throws_exception_when_idempotency_key_has_different_type(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->willReturn($this->existingTransaction(500, TransactionType::DEPOSIT));

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $this->expectException(IdempotencyConflictException::class);
        $this->expectExceptionMessage('This Idempotency-Key was already used with different parameters.');

        $this->walletService->withdraw(
            $this->merchant,
            $this->uuid,
            500,
            $this->key
        );
    }

    public function test_wallet_not_exist(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->never())
            ->method('lockForUpdate');

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->expectException(InsufficientBalanceException::class);
        $this->expectExceptionMessage('Insufficient balance.');

        $this->walletService->withdraw(
            $this->merchant,
            $this->uuid,
            500,
            $this->key
        );
    }

    //------------------------------------------------------<show>----------------------------------------------------

    public function test_show_returns_customer_wallet(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $result = $this->walletService->show(
            $this->merchant,
            $this->uuid
        );

        $this->assertSame($this->wallet, $result);
    }

    public function test_show_returns_zero_balance_wallet_when_customer_has_no_wallet(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn(null);

        $result = $this->walletService->show(
            $this->merchant,
            $this->uuid
        );

        $this->assertInstanceOf(Wallet::class, $result);
        $this->assertSame(0, (int) $result->balance);
        $this->assertFalse($result->exists); // در دیتابیس ساخته نشده
    }

    //--------------------------------------------------<transactions>--------------------------------------------------

    public function test_transactions_returns_empty_paginator_when_wallet_does_not_exist(): void
    {
        $this->expectCustomerLookup();

        $this->repositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->never())
            ->method('paginateTransactions');

        $result = $this->walletService->transactions(
            $this->merchant,
            $this->uuid,
            25
        );

        $this->assertSame(0, $result->total());
        $this->assertSame(25, $result->perPage());
        $this->assertCount(0, $result->items());
    }

    public function test_transactions_uses_15_items_per_page(): void
    {
        $paginator = new LengthAwarePaginator([], 0, 15);

        $this->customerRepositoryMock
            ->method('findByMerchantAndUuid')
            ->willReturn($this->customer);

        $this->repositoryMock
            ->method('findForCustomer')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('paginateTransactions')
            ->with($this->wallet, 15)
            ->willReturn($paginator);

        $result = $this->walletService->transactions(
            $this->merchant,
            $this->uuid
        );

        $this->assertSame(15, $result->perPage());
    }

    public function test_transactions_uses_custom_per_page(): void
    {
        $paginator = new LengthAwarePaginator([], 0, 5);

        $this->customerRepositoryMock
            ->method('findByMerchantAndUuid')
            ->willReturn($this->customer);

        $this->repositoryMock
            ->method('findForCustomer')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('paginateTransactions')
            ->with($this->wallet, 5)
            ->willReturn($paginator);

        $result = $this->walletService->transactions(
            $this->merchant,
            $this->uuid,
            5
        );

        $this->assertSame($paginator, $result);
    }
}
