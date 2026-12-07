<?php

namespace Tests\Unit;

use App\Exceptions\IdempotencyConflictException;
use App\Models\Merchant;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Repositories\WalletRepository;
use App\Services\WalletService;
use RuntimeException;
use Tests\TestCase;

class WalletServiceTest extends TestCase
{
    private Merchant $merchant;
    private Wallet $wallet;
    private $repositoryMock;
    private WalletService $walletService;
    protected function setUp(): void
    {
        parent::setUp();
        $this->merchant = new Merchant();
        $this->wallet = new Wallet();
        $this->wallet->balance = 1000;
        $this->repositoryMock = $this->createMock(WalletRepository::class);
        $this->walletService = new WalletService($this->repositoryMock);
    }
    //--------------------------------------------------<deposit>--------------------------------------------------
    public function test_deposit_success(): void
    {
        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("findCustomerbyMerchant")
            ->willReturn($this->merchant,);

        $this->repositoryMock
            ->expects($this->once())
            ->method("firstOrCreateForUser")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("lockForUpdateWallet")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByKey')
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
                "deposit",
                500,
                1000,
                1500,
                "550e8400-e29b-41d4-a716-446655440000"
            );
        $result = $this->walletService->deposit(
            $this->user,
            500,
            "550e8400-e29b-41d4-a716-446655440000"
        );
        $this->assertSame($this->wallet, $result);
        $this->assertSame(1500, $this->wallet->balance);
    }
    //
    public function test_deposit_fails_when_amount_is_zero_or_negative(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Amount must be greater than zero");
        $this->walletService->deposit($this->user, -50, "550e8400-e29b-41d4-a716-446656840000");
    }
    //
    public function test_deposit_does_not_duplicate_transaction(): void
    {
        $existing = new WalletTransaction();
        $existing->amount = 50;
        $existing->type = 'deposit';

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("firstOrCreateForUser")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("lockForUpdateWallet")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByKey')
            ->willReturn($existing);

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $result = $this->walletService->deposit(
            $this->user,
            50,
            "550e8400-e29b-41d4-a716-446656840000"
        );

        $this->assertSame($this->wallet, $result);
        $this->assertSame(1000, $this->wallet->balance); // موجودی تغییر نکرده
    }
    //
    public function test_deposit_throw_exception_when_idempotency_key_has_diffrent_amount(): void
    {
        $existing = new WalletTransaction();
        $existing->amount = 50;
        $existing->type = 'deposit';

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("firstOrCreateForUser")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("lockForUpdateWallet")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByKey')
            ->willReturn($existing);

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $this->expectException(IdempotencyConflictException::class);
        $this->expectExceptionMessage("This Idempotency-Key was already used with different parameters.");
        $this->walletService->deposit(
            $this->user,
            100,
            "550e8400-e29b-41d4-a716-446656840000"
        );
    }
    //
    public function test_deposit_throw_exception_when_idempotency_key_has_diffrent_type(): void
    {
        $existing = new WalletTransaction();
        $existing->amount = 50;
        $existing->type = 'withdraw';

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("firstOrCreateForUser")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("lockForUpdateWallet")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByKey')
            ->willReturn($existing);

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $this->expectException(IdempotencyConflictException::class);
        $this->expectExceptionMessage("This Idempotency-Key was already used with different parameters.");
        $this->walletService->deposit(
            $this->user,
            100,
            "550e8400-e29b-41d4-a716-446656840000"
        );
    }

    //--------------------------------------------------<withdraw>--------------------------------------------------

    public function test_withdraw_fails_when_amount_is_zero_or_negative(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->willReturn($this->wallet);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Amount must be greater than zero");
        $this->walletService->withdraw($this->user, -50, "550e8400-e29b-41d4-a716-446656840000");
    }
    //||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||
    public function test_withdraw_success(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("findForUserLocked")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("findTransactionByKey")
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->once())
            ->method("updateBalance")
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
                "withdrawal",
                500,
                1000,
                500,
                "550e8400-e29b-41d4-a716-446655440000"
            );
        $result = $this->walletService->withdraw(
            $this->user,
            500,
            "550e8400-e29b-41d4-a716-446655440000"
        );
        $this->assertSame($this->wallet, $result);
        $this->assertSame(500, $this->wallet->balance);
    }
    //||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||||
    public function test_withdraw_fails_when_balance_is_insufficient(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("findForUserLocked")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("findTransactionByKey")
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->never())
            ->method("updateBalance");
        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');
        $this->expectException(RuntimeException::class);
        $result = $this->walletService->withdraw(
            $this->user,
            1100,
            "550e8400-e29b-41d4-a716-446655440000"
        );
    }

    public function test_withdraw_succeeds_when_amount_equals_balance(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("findForUserLocked")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("findTransactionByKey")
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->once())
            ->method("updateBalance")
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
                "withdrawal",
                1000,
                1000,
                0,
                "550e8400-e29b-41d4-a716-446655440000"
            );
        $result = $this->walletService->withdraw(
            $this->user,
            1000,
            "550e8400-e29b-41d4-a716-446655440000"
        );
        $this->assertSame($this->wallet, $result);
        $this->assertSame(0, $this->wallet->balance);
    }

    //
    public function test_withdraw_does_not_duplicate_transaction(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->willReturn($this->wallet);

        $existing = new WalletTransaction();
        $existing->amount = 500;
        $existing->type = 'withdrawal';

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("findForUserLocked")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByKey')
            ->willReturn($existing);

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $result = $this->walletService->withdraw(
            $this->user,
            500,
            "550e8400-e29b-41d4-a716-446656840000"
        );

        $this->assertSame($this->wallet, $result);
        $this->assertSame(1000, $this->wallet->balance); // موجودی تغییر نکرده
    }

    public function test_withdraw_throws_exception_when_idempotency_key_has_different_amount(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->willReturn($this->wallet);

        $existing = new WalletTransaction();
        $existing->amount = 500;
        $existing->type = 'withdrawal';

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("findForUserLocked")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByKey')
            ->willReturn($existing);

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $this->expectException(IdempotencyConflictException::class);
        $this->expectExceptionMessage("This Idempotency-Key was already used with different parameters.");
        $result = $this->walletService->withdraw(
            $this->user,
            600,
            "550e8400-e29b-41d4-a716-446656840000"
        );
    }
    public function test_withdraw_throws_exception_when_idempotency_key_has_different_type(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->willReturn($this->wallet);

        $existing = new WalletTransaction();
        $existing->amount = 500;
        $existing->type = 'deposit';

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("findForUserLocked")
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findTransactionByKey')
            ->willReturn($existing);

        $this->repositoryMock
            ->expects($this->never())
            ->method('updateBalance');

        $this->repositoryMock
            ->expects($this->never())
            ->method('createTransaction');

        $this->expectException(IdempotencyConflictException::class);
        $this->expectExceptionMessage("This Idempotency-Key was already used with different parameters.");
        $result = $this->walletService->withdraw(
            $this->user,
            500,
            "550e8400-e29b-41d4-a716-446656840000"
        );
    }
    public function test_wallet_not_exist(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->willReturn(null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Insufficient balance.");
        $this->walletService->withdraw(
            $this->user,
            500,
            "550e8400-e29b-41d4-a716-446656840000"
        );
    }
}
