<?php

namespace Tests\Unit\Service;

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

        $this->merchant = new Merchant();
        $this->merchant->setRelation('activeFeeSetting', $this->feeSetting);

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

    //--------------------------------------------------<helpers>--------------------------------------------------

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
            ->willReturnCallback(fn($callback) => $callback());
    }

    // The standard path for a deposit, up to the idempotency check stage.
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

    //The common path for 'withdraw' prior to the idempotency check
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

    private function expectGuardReturns(int $amount, TransactionType $type, ?WalletTransaction $result): void
    {
        $this->idempotencyGuardMock
            ->expects($this->once())
            ->method('check')
            ->with($this->wallet, self::KEY, $amount, $type)
            ->willReturn($result);
    }

    private function expectFeeTotal(int $amount, int $total): void
    {
        $this->feeCalculatorMock
            ->expects($this->once())
            ->method('calculator')
            ->with($this->feeSetting, $amount)
            ->willReturn($total);
    }

    private function expectBalanceUpdate(int $newBalance): void
    {
        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('updateBalance')
            ->with($this->wallet, $newBalance)
            ->willReturnCallback(function ($wallet, $balance) {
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

    //--------------------------------------------------<show>--------------------------------------------------

    public function test_show_returns_customer_wallet(): void
    {
        $this->expectCustomerFound();

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $result = $this->walletService->show($this->merchant, $this->uuid);

        $this->assertSame($this->wallet, $result);
    }

    public function test_show_returns_empty_wallet_with_zero_balance_when_customer_has_no_wallet(): void
    {
        $this->expectCustomerFound();

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('findForCustomer')
            ->with($this->customer)
            ->willReturn(null);

        $result = $this->walletService->show($this->merchant, $this->uuid);

        $this->assertInstanceOf(Wallet::class, $result);
        $this->assertEquals(0, $result->balance);
        $this->assertFalse($result->exists); // ذخیره نشده
    }

    public function test_show_propagates_exception_when_customer_not_found(): void
    {
        $this->customerRepositoryMock
            ->expects($this->once())
            ->method('findByMerchantAndUuid')
            ->willThrowException(new ModelNotFoundException());

        $this->walletRepositoryMock->expects($this->never())->method('findForCustomer');

        $this->expectException(ModelNotFoundException::class);
        $this->walletService->show($this->merchant, $this->uuid);
    }

    //--------------------------------------------------<deposit>--------------------------------------------------

    public function test_deposit_success(): void
    {
        $this->expectDepositFlowUntilGuard();
        $this->expectGuardReturns(500, TransactionType::DEPOSIT, null);
        $this->expectBalanceUpdate(1500);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with(
                $this->wallet,
                TransactionType::DEPOSIT,
                500,
                1000,
                1500,
                self::KEY
            );

        // deposit کارمزد ندارد
        $this->feeCalculatorMock->expects($this->never())->method('calculator');
        $this->chargeRepositoryMock->expects($this->never())->method('create');

        $result = $this->walletService->deposit($this->merchant, $this->uuid, 500, self::KEY);

        $this->assertSame($this->wallet, $result);
        $this->assertSame(1500, $this->wallet->balance);
    }

    #[DataProvider('invalidAmounts')]
    public function test_deposit_fails_when_amount_is_zero_or_negative(int $amount): void
    {
        // اعتبارسنجی قبل از هر دسترسی به دیتابیس انجام می‌شود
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
        $this->assertSame(1000, $this->wallet->balance); // موجودی تغییر نکرده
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

        $this->assertSame(1000, $this->wallet->balance);
    }

    //--------------------------------------------------<withdraw>--------------------------------------------------

    public function test_withdraw_success_without_fee(): void
    {
        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(500, TransactionType::WITHDRAWAL, null);
        $this->expectFeeTotal(500, 500); // کارمزد صفر
        $this->expectBalanceUpdate(500);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with(
                $this->wallet,
                TransactionType::WITHDRAWAL,
                500,
                1000,
                500,
                self::KEY
            )
            ->willReturn(new WalletTransaction());

        $this->chargeRepositoryMock->expects($this->never())->method('create');

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, 500, self::KEY);

        $this->assertSame($this->wallet, $result);
        $this->assertSame(500, $this->wallet->balance);
    }

    public function test_withdraw_success_with_fee_creates_charge(): void
    {
        $transaction = new WalletTransaction();

        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(500, TransactionType::WITHDRAWAL, null);
        $this->expectFeeTotal(500, 550); // ۵۰ تومان کارمزد
        $this->expectBalanceUpdate(450);

        // مبلغ تراکنش همان مبلغ درخواستی است، کارمزد جدا ثبت می‌شود
        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with(
                $this->wallet,
                TransactionType::WITHDRAWAL,
                500,
                1000,
                450,
                self::KEY
            )
            ->willReturn($transaction);

        $this->chargeRepositoryMock
            ->expects($this->once())
            ->method('create')
            ->with($transaction, ChargeType::FEE, 50, 7)
            ->willReturn(new WalletTransactionCharge());

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, 500, self::KEY);

        $this->assertSame($this->wallet, $result);
        $this->assertSame(450, $this->wallet->balance);
    }

    public function test_withdraw_passes_null_fee_setting_to_calculator_when_merchant_has_none(): void
    {
        $this->merchant->setRelation('activeFeeSetting', null);

        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(500, TransactionType::WITHDRAWAL, null);

        $this->feeCalculatorMock
            ->expects($this->once())
            ->method('calculator')
            ->with(null, 500)
            ->willReturn(500);

        $this->expectBalanceUpdate(500);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->willReturn(new WalletTransaction());

        $this->chargeRepositoryMock->expects($this->never())->method('create');

        $this->walletService->withdraw($this->merchant, $this->uuid, 500, self::KEY);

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
        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(1100, TransactionType::WITHDRAWAL, null);
        $this->expectFeeTotal(1100, 1100);
        $this->expectNoMoneyMovement();

        $this->expectException(InsufficientBalanceException::class);
        $this->expectExceptionMessage('Insufficient balance.');

        $this->walletService->withdraw($this->merchant, $this->uuid, 1100, self::KEY);
    }

    public function test_withdraw_fails_when_amount_fits_but_amount_plus_fee_exceeds_balance(): void
    {
        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(1000, TransactionType::WITHDRAWAL, null);
        $this->expectFeeTotal(1000, 1050); // مبلغ به‌تنهایی کافی است ولی با کارمزد نه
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
            ->with(
                $this->wallet,
                TransactionType::WITHDRAWAL,
                1000,
                1000,
                0,
                self::KEY
            )
            ->willReturn(new WalletTransaction());

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, 1000, self::KEY);

        $this->assertSame($this->wallet, $result);
        $this->assertSame(0, $this->wallet->balance);
    }

    public function test_withdraw_succeeds_when_amount_plus_fee_equals_balance(): void
    {
        $transaction = new WalletTransaction();

        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(950, TransactionType::WITHDRAWAL, null);
        $this->expectFeeTotal(950, 1000);
        $this->expectBalanceUpdate(0);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('createTransaction')
            ->with($this->wallet, TransactionType::WITHDRAWAL, 950, 1000, 0, self::KEY)
            ->willReturn($transaction);

        $this->chargeRepositoryMock
            ->expects($this->once())
            ->method('create')
            ->with($transaction, ChargeType::FEE, 50, 7)
            ->willReturn(new WalletTransactionCharge());

        $this->walletService->withdraw($this->merchant, $this->uuid, 950, self::KEY);

        $this->assertSame(0, $this->wallet->balance);
    }

    public function test_withdraw_does_not_duplicate_transaction(): void
    {
        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(500, TransactionType::WITHDRAWAL, new WalletTransaction());

        // در تکرار درخواست، کارمزد هم دوباره محاسبه یا ثبت نمی‌شود
        $this->feeCalculatorMock->expects($this->never())->method('calculator');
        $this->expectNoMoneyMovement();

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, 500, self::KEY);

        $this->assertSame($this->wallet, $result);
        $this->assertSame(1000, $this->wallet->balance); // موجودی تغییر نکرده
    }

    public function test_withdraw_replay_succeeds_even_if_balance_is_now_lower_than_amount(): void
    {
        $this->wallet->balance = 0;

        $this->expectWithdrawFlowUntilGuard();
        $this->expectGuardReturns(500, TransactionType::WITHDRAWAL, new WalletTransaction());
        $this->expectNoMoneyMovement();

        $result = $this->walletService->withdraw($this->merchant, $this->uuid, 500, self::KEY);

        $this->assertSame($this->wallet, $result);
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

    //--------------------------------------------------<customer not found>--------------------------------------------------

    #[DataProvider('moneyOperations')]
    public function test_money_operations_stop_when_customer_not_found(string $method): void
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

    //--------------------------------------------------<transactions>--------------------------------------------------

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
            ->method('findForCustomer')
            ->willReturn($this->wallet);

        $this->walletRepositoryMock
            ->expects($this->once())
            ->method('paginateTransactions')
            ->with($this->wallet, 40)
            ->willReturn($paginator);

        $result = $this->walletService->transactions($this->merchant, $this->uuid, 40);

        $this->assertSame(40, $result->perPage());
    }

    //--------------------------------------------------<data providers>--------------------------------------------------

    public static function invalidAmounts(): array
    {
        return [
            'zero'           => [0],
            'negative'       => [-50],
            'minus one'      => [-1],
        ];
    }

    public static function moneyOperations(): array
    {
        return [
            'deposit'  => ['deposit'],
            'withdraw' => ['withdraw'],
        ];
    }
}
