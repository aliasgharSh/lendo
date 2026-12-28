<?php

namespace Tests\Unit\Service;

use App\DTOs\WithdrawalResult;
use App\Enums\ChargeType;
use App\Enums\TransactionType;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\InvalidAmountException;
use App\Models\Customer;
use App\Models\Merchant;
use App\Models\MerchantFeeSetting;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\WalletTransactionCharge;
use App\Repositories\CustomerRepository;
use App\Repositories\WalletRepository;
use App\Repositories\WalletTransactionChargeRepository;
use App\Services\FeeCalculator;
use App\Services\WalletIdempotencyGuard;
use App\Services\WalletService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\TestCase;

class WalletServiceTest extends TestCase
{
    private const KEY = '550e8400-e29b-41d4-a716-446655440000';

    private string $uuid;
    private Merchant $merchant;
    private Customer $customer;
    private Wallet $wallet;
    private MerchantFeeSetting $feeSetting;

    private MockObject $customerRepositoryMock;
    private MockObject $walletRepositoryMock;
    private MockObject $chargeRepositoryMock;
    private MockObject $idempotencyGuardMock;
    private MockObject $feeCalculatorMock;

    private WalletService $walletService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->uuid = '4d8f2a61-c7b3-49e5-a014-9f6b2d8c7350';

        $this->feeSetting = (new MerchantFeeSetting())->forceFill(['id' => 7]);

        // متد nullable است؛ در صورت عدم تنظیم صریح، مقدار null برمی‌گردد.
        $this->merchant = $this->createMock(Merchant::class);
        $this->customer = new Customer();

        $this->wallet = new Wallet();
        $this->wallet->balance = 1000;

        $this->customerRepositoryMock = $this->createMock(CustomerRepository::class);
        $this->walletRepositoryMock = $this->createMock(WalletRepository::class);
        $this->chargeRepositoryMock = $this->createMock(WalletTransactionChargeRepository::class);
        $this->idempotencyGuardMock = $this->createMock(WalletIdempotencyGuard::class);
        $this->feeCalculatorMock = $this->createMock(FeeCalculator::class);

        $this->walletService = new WalletService(
            $this->customerRepositoryMock,
            $this->walletRepositoryMock,
            $this->chargeRepositoryMock,
            $this->idempotencyGuardMock,
            $this->feeCalculatorMock
        );
    }

    // -------------------------------------------------- Helpers --------------------------------------------------

    private function expectCustomerFound(): void
    {
        $this->customerRepositoryMock
            ->expects($this->once())
            ->method('findByMerchantAndUuid')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);
    }

    private function expectDbTransaction(): void
    {
        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('transaction')
            ->willReturnCallback(fn(callable $callback) => $callback());
    }

    private function expectDepositFlowUntilGuard(): void
    {
        $this->expectCustomerFound();
        $this->expectDbTransaction();

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('firstOrCreateForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);
    }

    private function expectWithdrawFlowUntilGuard(): void
    {
        $this->expectCustomerFound();
        $this->expectDbTransaction();

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('lockForUpdate')
            ->with($this->wallet)
            ->willReturn($this->wallet);
    }

    private function expectGuardReturns(
        int $amount,
        TransactionType $type,
        ?WalletTransaction $result
    ): void {
        $this->idempotencyGuardMock
            ->expects($this->once())
            ->method('check')
            ->with($this->wallet, self::KEY, $amount, $type)
            ->willReturn($result);
    }

    private function expectFeeTotal(
        int $amount,
        int $total,
        ?MerchantFeeSetting $setting = null
    ): void {
        $this->feeCalculatorMock
            ->expects($this->once())
            ->method('calculator')
            ->with($setting, $amount)
            ->willReturn($total);
    }

    private function expectBalanceUpdate(int $newBalance): void
    {
        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('updateBalance')
            ->with($this->wallet, $newBalance)
            ->willReturnCallback(function (Wallet $wallet, int $balance) {
                $wallet->balance = $balance;
                return true;
            });
    }

    private function expectNoMoneyMovement(): void
    {
        $this->walletRepositoryMock->expects($this->never())->method('updateBalance');
        $this->walletRepositoryMock->expects($this->never())->method('createTransaction');
        $this->chargeRepositoryMock->expects($this->never())->method('create');
    }

    /**
     * تراکنش قبلی برای تست replay؛ رابطه charges بدون اتصال به دیتابیس Mock می‌شود.
     */
    private function makePreviousTransaction(
        int $amount = 500,
        int $afterBalance = 450,
        int $fee = 50
    ): WalletTransaction {
        $charges = $this->getMockBuilder(\Illuminate\Database\Eloquent\Relations\HasMany::class)
            ->disableOriginalConstructor()
            ->addMethods(['where', 'sum'])
            ->getMock();

        $charges->expects($this->once())
            ->method('where')
            ->with('type', ChargeType::Fee)
            ->willReturnSelf();

        $charges->expects($this->once())
            ->method('sum')
            ->with('amount')
            ->willReturn($fee);

        $transaction = $this->getMockBuilder(WalletTransaction::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['charges'])
            ->getMock();

        $transaction->forceFill([
            'amount' => $amount,
            'after_balance' => $afterBalance,
            'type' => TransactionType::WITHDRAWAL,
        ]);

        $transaction->expects($this->once())
            ->method('charges')
            ->willReturn($charges);

        return $transaction;
    }


    // -------------------------------------------------- show --------------------------------------------------

    public function test_show_returns_customer_wallet(): void
    {
        $this->expectCustomerFound();

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->assertSame(
            $this->wallet,
            $this->walletService->show($this->merchant, $this->uuid)
        );
    }

    public function test_show_returns_unsaved_zero_balance_wallet_when_wallet_does_not_exist(): void
    {
        $this->expectCustomerFound();

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn(null);

        $result = $this->walletService->show($this->merchant, $this->uuid);

        $this->assertInstanceOf(Wallet::class, $result);
        $this->assertSame(0, $result->balance);
        $this->assertFalse($result->exists);
    }

    public function test_show_propagates_exception_when_customer_is_not_found(): void
    {
        $this->customerRepositoryMock
            ->expects($this->once())
            ->method('findByMerchantAndUuid')
            ->willThrowException(new ModelNotFoundException());

        $this->walletRepositoryMock->expects($this->never())->method('findForCustomer');

        $this->expectException(ModelNotFoundException::class);
        $this->walletService->show($this->merchant, $this->uuid);
    }

    // -------------------------------------------------- deposit --------------------------------------------------

    public function test_deposit_success(): void
    {
        $this->expectDepositFlowUntilGuard();
        $this->expectGuardReturns(500, TransactionType::DEPOSIT, null);
        $this->expectBalanceUpdate(1500);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with($this->wallet, TransactionType::DEPOSIT, 500, 1000, 1500, self::KEY);

        $this->feeCalculatorMock->expects($this->never())->method('calculator');
        $this->chargeRepositoryMock->expects($this->never())->method('create');

        $result = $this->walletService->deposit($this->merchant, $this->uuid, 500, self::KEY);

        $this->assertSame($this->wallet, $result);
        $this->assertSame(1500, $this->wallet->balance);
    }

    #[DataProvider('invalidAmounts')]
    public function test_deposit_fails_when_amount_is_zero_or_negative(int $amount): void
    {
        $this->customerRepositoryMock->expects($this->never())->method('findByMerchantAndUuid');
        $this->walletRepositoryMock->expects($this->never())->method('transaction');

        $this->expectException(InvalidAmountException::class);
        $this->expectExceptionMessage('Amount must be greater than zero');

        $this->walletService->deposit($this->merchant, $this->uuid, $amount, self::KEY);
    }

    public function test_deposit_does_not_duplicate_transaction(): void
    {
        $this->expectDepositFlowUntilGuard();
        $this->expectGuardReturns(500, TransactionType::DEPOSIT, new WalletTransaction());
        $this->expectNoMoneyMovement();

        $result = $this->walletService->deposit($this->merchant, $this->uuid, 500, self::KEY);

        $this->assertSame($this->wallet, $result);
        $this->assertSame(1000, $this->wallet->balance);
    }

    public function test_deposit_throws_exception_when_idempotency_key_conflicts(): void
    {
        $this->expectDepositFlowUntilGuard();

        $this->idempotencyGuardMock
            ->expects($this->once())
            ->method('check')
            ->with($this->wallet, self::KEY, 100, TransactionType::DEPOSIT)
            ->willThrowException(new IdempotencyConflictException());

        $this->expectNoMoneyMovement();

        $this->expectException(IdempotencyConflictException::class);
        $this->walletService->deposit($this->merchant, $this->uuid, 100, self::KEY);
    }

    // -------------------------------------------------- withdraw --------------------------------------------------

    public function test_withdraw_success_without_fee(): void
    {
        $amount = 500;

        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns($amount, TransactionType::WITHDRAWAL, null);
        $this->expectFeeTotal($amount, $amount);
        $this->expectBalanceUpdate(500);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with($this->wallet, TransactionType::WITHDRAWAL, 500, 1000, 500, self::KEY)
            ->willReturn(new WalletTransaction());

        $this->chargeRepositoryMock->expects($this->never())->method('create');

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, $amount, self::KEY);

        $this->assertInstanceOf(WithdrawalResult::class, $result);
        $this->assertSame($this->wallet, $result->wallet);
        $this->assertSame(500, $result->requestedAmount);
        $this->assertSame(0, $result->fee);
        $this->assertSame(500, $result->remainingBalance);
        $this->assertSame(500, $this->wallet->balance);
    }

    public function test_withdraw_success_with_fee_creates_charge(): void
    {
        $amount = 500;
        $totalAmount = 550;
        $fee = 50;
        $remainingBalance = 450;
        $transaction = new WalletTransaction();

        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns($amount, TransactionType::WITHDRAWAL, null);

        $this->merchant
            ->expects($this->once())
            ->method('activeFeeSettingFor')
            ->with(TransactionType::WITHDRAWAL)
            ->willReturn($this->feeSetting);

        $this->expectFeeTotal($amount, $totalAmount, $this->feeSetting);
        $this->expectBalanceUpdate($remainingBalance);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with($this->wallet, TransactionType::WITHDRAWAL, $amount, 1000, $remainingBalance, self::KEY)
            ->willReturn($transaction);

        $this->chargeRepositoryMock
            ->expects($this->once())
            ->method('create')
            ->with($transaction, ChargeType::Fee, $fee, $this->feeSetting->id)
            ->willReturn(new WalletTransactionCharge());

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, $amount, self::KEY);

        $this->assertSame(500, $result->requestedAmount);
        $this->assertSame(50, $result->fee);
        $this->assertSame(450, $result->remainingBalance);
        $this->assertSame(450, $this->wallet->balance);
    }

    public function test_withdraw_passes_null_fee_setting_to_calculator_when_merchant_has_none(): void
    {
        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(500, TransactionType::WITHDRAWAL, null);

        $this->merchant
            ->expects($this->once())
            ->method('activeFeeSettingFor')
            ->with(TransactionType::WITHDRAWAL)
            ->willReturn(null);

        $this->expectFeeTotal(500, 500, null);
        $this->expectBalanceUpdate(500);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with($this->wallet, TransactionType::WITHDRAWAL, 500, 1000, 500, self::KEY)
            ->willReturn(new WalletTransaction());

        $this->chargeRepositoryMock->expects($this->never())->method('create');

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, 500, self::KEY);

        $this->assertSame(500, $result->requestedAmount);
        $this->assertSame(0, $result->fee);
        $this->assertSame(500, $result->remainingBalance);
        $this->assertSame(500, $this->wallet->balance);
    }

    #[DataProvider('invalidAmounts')]
    public function test_withdraw_fails_when_amount_is_zero_or_negative(int $amount): void
    {
        $this->customerRepositoryMock->expects($this->never())->method('findByMerchantAndUuid');
        $this->walletRepositoryMock->expects($this->never())->method('transaction');
        $this->walletRepositoryMock->expects($this->never())->method('findForCustomer');

        $this->expectException(InvalidAmountException::class);
        $this->expectExceptionMessage('Amount must be greater than zero');

        $this->walletService->withdraw($this->merchant, $this->uuid, $amount, self::KEY);
    }

    public function test_withdraw_fails_when_balance_is_insufficient(): void
    {
        $amount = 1100;

        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns($amount, TransactionType::WITHDRAWAL, null);
        $this->expectFeeTotal($amount, $amount);
        $this->expectNoMoneyMovement();

        $this->expectException(InsufficientBalanceException::class);
        $this->expectExceptionMessage('Insufficient balance.');

        $this->walletService->withdraw($this->merchant, $this->uuid, $amount, self::KEY);
    }

    public function test_withdraw_fails_when_amount_plus_fee_exceeds_balance(): void
    {
        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(1000, TransactionType::WITHDRAWAL, null);

        $this->merchant
            ->expects($this->once())
            ->method('activeFeeSettingFor')
            ->with(TransactionType::WITHDRAWAL)
            ->willReturn($this->feeSetting);

        $this->expectFeeTotal(1000, 1050, $this->feeSetting);
        $this->expectNoMoneyMovement();

        $this->expectException(InsufficientBalanceException::class);
        $this->walletService->withdraw($this->merchant, $this->uuid, 1000, self::KEY);
    }

    public function test_withdraw_succeeds_when_amount_equals_balance(): void
    {
        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(1000, TransactionType::WITHDRAWAL, null);
        $this->expectFeeTotal(1000, 1000);
        $this->expectBalanceUpdate(0);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with($this->wallet, TransactionType::WITHDRAWAL, 1000, 1000, 0, self::KEY)
            ->willReturn(new WalletTransaction());

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, 1000, self::KEY);

        $this->assertInstanceOf(WithdrawalResult::class, $result);
        $this->assertSame($this->wallet, $result->wallet);
        $this->assertSame(1000, $result->requestedAmount);
        $this->assertSame(0, $result->fee);
        $this->assertSame(0, $result->remainingBalance);
        $this->assertSame(0, $this->wallet->balance);
    }

    public function test_withdraw_succeeds_when_amount_plus_fee_equals_balance(): void
    {
        $transaction = new WalletTransaction();

        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(950, TransactionType::WITHDRAWAL, null);

        $this->merchant
            ->expects($this->once())
            ->method('activeFeeSettingFor')
            ->with(TransactionType::WITHDRAWAL)
            ->willReturn($this->feeSetting);

        $this->expectFeeTotal(950, 1000, $this->feeSetting);
        $this->expectBalanceUpdate(0);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with($this->wallet, TransactionType::WITHDRAWAL, 950, 1000, 0, self::KEY)
            ->willReturn($transaction);

        $this->chargeRepositoryMock
            ->expects($this->once())
            ->method('create')
            ->with($transaction, ChargeType::Fee, 50, 7)
            ->willReturn(new WalletTransactionCharge());

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, 950, self::KEY);

        $this->assertSame(950, $result->requestedAmount);
        $this->assertSame(50, $result->fee);
        $this->assertSame(0, $result->remainingBalance);
        $this->assertSame(0, $this->wallet->balance);
    }

    public function test_withdraw_replays_previous_result_without_moving_money(): void
    {
        $this->wallet->balance = 0;
        $previousTransaction = $this->makePreviousTransaction(
            amount: 500,
            afterBalance: 450,
            fee: 50
        );

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findTransactionByIdempotencyKey')
            ->with($this->wallet, self::KEY)
            ->willReturn($previousTransaction);

        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(500, TransactionType::WITHDRAWAL, $previousTransaction);
        $this->feeCalculatorMock->expects($this->never())->method('calculator');
        $this->expectNoMoneyMovement();

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, 500, self::KEY);

        $this->assertInstanceOf(WithdrawalResult::class, $result);
        $this->assertSame($this->wallet, $result->wallet);
        $this->assertSame(500, $result->requestedAmount);
        $this->assertSame(50, $result->fee);
        $this->assertSame(450, $result->remainingBalance);
        $this->assertSame(0, $this->wallet->balance);
    }


    public function test_withdraw_throws_exception_when_idempotency_key_conflicts(): void
    {
        $this->expectWithdrawFlowUntilGuard();

        $this->idempotencyGuardMock
            ->expects($this->once())
            ->method('check')
            ->with($this->wallet, self::KEY, 600, TransactionType::WITHDRAWAL)
            ->willThrowException(new IdempotencyConflictException());

        $this->feeCalculatorMock->expects($this->never())->method('calculator');
        $this->expectNoMoneyMovement();

        $this->expectException(IdempotencyConflictException::class);
        $this->walletService->withdraw($this->merchant, $this->uuid, 600, self::KEY);
    }

    public function test_withdraw_fails_when_wallet_does_not_exist(): void
    {
        $this->expectCustomerFound();
        $this->expectDbTransaction();

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn(null);

        $this->walletRepositoryMock->expects($this->never())->method('lockForUpdate');
        $this->idempotencyGuardMock->expects($this->never())->method('check');
        $this->expectNoMoneyMovement();

        $this->expectException(InsufficientBalanceException::class);
        $this->expectExceptionMessage('Insufficient balance.');

        $this->walletService->withdraw($this->merchant, $this->uuid, 500, self::KEY);
    }

    // -------------------------------------------------- customer not found --------------------------------------------------

    #[DataProvider('moneyOperations')]
    public function test_money_operations_stop_when_customer_is_not_found(string $method): void
    {
        $this->customerRepositoryMock
            ->expects($this->once())
            ->method('findByMerchantAndUuid')
            ->willThrowException(new ModelNotFoundException());

        $this->walletRepositoryMock->expects($this->never())->method('transaction');
        $this->expectNoMoneyMovement();

        $this->expectException(ModelNotFoundException::class);
        $this->walletService->{$method}($this->merchant, $this->uuid, 500, self::KEY);
    }

    // -------------------------------------------------- transactions --------------------------------------------------

    public function test_transactions_returns_empty_paginator_when_wallet_does_not_exist(): void
    {
        $this->expectCustomerFound();

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn(null);

        $this->walletRepositoryMock->expects($this->never())->method('paginateTransactions');

        $result = $this->walletService->transactions($this->merchant, $this->uuid, 10);

        $this->assertSame(0, $result->total());
        $this->assertSame(10, $result->perPage());
        $this->assertCount(0, $result->items());
    }

    public function test_transactions_uses_15_items_per_page_by_default(): void
    {
        $paginator = new LengthAwarePaginator([], 0, 15);

        $this->expectCustomerFound();

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('paginateTransactions')
            ->with($this->wallet, 15)
            ->willReturn($paginator);

        $result = $this->walletService->transactions($this->merchant, $this->uuid);

        $this->assertSame($paginator, $result);
        $this->assertSame(15, $result->perPage());
    }

    public function test_transactions_passes_custom_per_page_to_repository(): void
    {
        $paginator = new LengthAwarePaginator([], 0, 40);

        $this->expectCustomerFound();

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('paginateTransactions')
            ->with($this->wallet, 40)
            ->willReturn($paginator);

        $result = $this->walletService->transactions($this->merchant, $this->uuid, 40);

        $this->assertSame(40, $result->perPage());
    }

    // -------------------------------------------------- transfer --------------------------------------------------

    public function test_transfer_rejects_transfer_to_same_customer(): void
    {
        $this->customerRepositoryMock->expects($this->never())->method('findByMerchantAndUuid');
        $this->walletRepositoryMock->expects($this->never())->method('transaction');

        $this->expectException(ValidationException::class);
        $this->walletService->transfer($this->merchant, $this->uuid, $this->uuid, 100, self::KEY);
    }

    public function test_transfer_rejects_invalid_amount_before_repository_calls(): void
    {
        $this->customerRepositoryMock->expects($this->never())->method('findByMerchantAndUuid');
        $this->walletRepositoryMock->expects($this->never())->method('transaction');

        $this->expectException(InvalidAmountException::class);
        $this->walletService->transfer($this->merchant, $this->uuid, 'recipient-uuid', 0, self::KEY);
    }

    public function test_transfer_fails_when_sender_wallet_does_not_exist(): void
    {
        $recipientUuid = 'recipient-uuid';

        $this->customerRepositoryMock
            ->expects($this->once())
            ->method('findByMerchantAndUuid')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->expectDbTransaction();

        $this->customerRepositoryMock
            ->expects($this->once())
            ->method('firstOrCreateByMerchantAndUuid')
            ->with($this->merchant, $recipientUuid)
            ->willReturn(new Customer());

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn(null);

        $this->walletRepositoryMock->expects($this->never())->method('firstOrCreateForCustomer');
        $this->expectNoMoneyMovement();

        $this->expectException(InsufficientBalanceException::class);
        $this->walletService->transfer($this->merchant, $this->uuid, $recipientUuid, 100, self::KEY);
    }

    // -------------------------------------------------- data providers --------------------------------------------------

    public static function invalidAmounts(): array
    {
        return [
            'zero' => [0],
            'negative' => [-50],
            'minus one' => [-1],
        ];
    }

    public static function moneyOperations(): array
    {
        return [
            'deposit' => ['deposit'],
            'withdraw' => ['withdraw'],
        ];
    }
}
