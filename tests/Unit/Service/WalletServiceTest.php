<?php

namespace Tests\Unit\Service;

use App\Exceptions\IdempotencyConflictException;
use Tests\TestCase;
use App\Models\Merchant;
use App\Models\Wallet;
use App\Models\Customer;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Repositories\WalletRepository;
use Illuminate\Pagination\LengthAwarePaginator;
use RuntimeException;

use function PHPUnit\Framework\callback;

class WalletServiceTest extends TestCase
{
    private string $uuid;
    private Merchant $merchant;
    private Wallet $wallet;
    private WalletRepository $repositoryMock;
    private WalletService $walletService;
    private Customer $customer;
    protected function setUp(): void
    {
        parent::setUp();

        $this->uuid = '4d8f2a61-c7b3-49e5-a014-9f6b2d8c7350';

        $this->merchant = new Merchant();
        $this->customer = new Customer();

        $this->wallet = new Wallet();
        $this->wallet->balance = 1000;

        $this->repositoryMock = $this->createMock(WalletRepository::class);

        $this->walletService = new WalletService(
            $this->repositoryMock
        );
    }
    //--------------------------------------------------<deposit>--------------------------------------------------
    public function test_deposit_success(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("firstOrCreateForUser")
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("lockForUpdateWallet")
            ->with($this->wallet)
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
            $this->merchant,
            $this->uuid,
            500,
            "550e8400-e29b-41d4-a716-446655440000"
        );
        $this->assertSame($this->wallet, $result);
        $this->assertSame(1500, $this->wallet->balance);
    }

    public function test_deposit_fails_when_amount_is_zero_or_negative(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Amount must be greater than zero");
        $this->walletService->deposit($this->merchant, $this->uuid, -50, "550e8400-e29b-41d4-a716-446656840000");
    }

    public function test_deposit_does_not_duplicate_transaction(): void
    {
        $existing = new WalletTransaction();
        $existing->amount = 50;
        $existing->type = 'deposit';

        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("firstOrCreateForUser")
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("lockForUpdateWallet")
            ->with($this->wallet)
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
            $this->merchant,
            $this->uuid,
            50,
            "550e8400-e29b-41d4-a716-446656840000"
        );

        $this->assertSame($this->wallet, $result);
        $this->assertSame(1000, $this->wallet->balance); // موجودی تغییر نکرده
    }

    public function test_deposit_throw_exception_when_idempotency_key_has_diffrent_amount(): void
    {
        $existing = new WalletTransaction();
        $existing->amount = 50;
        $existing->type = 'deposit';

        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("firstOrCreateForUser")
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("lockForUpdateWallet")
            ->with($this->wallet)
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
            $this->merchant,
            $this->uuid,
            100,
            "550e8400-e29b-41d4-a716-446656840000"
        );
    }

    public function test_deposit_throw_exception_when_idempotency_key_has_diffrent_type(): void
    {
        $existing = new WalletTransaction();
        $existing->amount = 50;
        $existing->type = 'withdraw';

        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("firstOrCreateForUser")
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->expects($this->once())
            ->method("lockForUpdateWallet")
            ->with($this->wallet)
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
            $this->merchant,
            $this->uuid,
            100,
            "550e8400-e29b-41d4-a716-446656840000"
        );
    }

    //--------------------------------------------------<withdraw>--------------------------------------------------

    public function test_withdraw_fails_when_amount_is_zero_or_negative(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->willReturn($this->wallet);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Amount must be greater than zero");
        $this->walletService->withdraw($this->merchant, $this->uuid, -50, "550e8400-e29b-41d4-a716-446656840000");
    }

    public function test_withdraw_success(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("findForUserLocked")
            ->with($this->customer)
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
            $this->merchant,
            $this->uuid,
            500,
            "550e8400-e29b-41d4-a716-446655440000"
        );
        $this->assertSame($this->wallet, $result);
        $this->assertSame(500, $this->wallet->balance);
    }

    public function test_withdraw_fails_when_balance_is_insufficient(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->with($this->customer)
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
            ->method('createTransaction')
        ;
        $this->expectException(RuntimeException::class);
        $this->walletService->withdraw(
            $this->merchant,
            $this->uuid,
            1100,
            "550e8400-e29b-41d4-a716-446655440000"
        );
    }

    public function test_withdraw_succeeds_when_amount_equals_balance(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->with($this->customer)
            ->willReturn($this->wallet);

        $this->repositoryMock
            ->method('transaction')
            ->willReturnCallback(
                fn($callback) => $callback()
            );

        $this->repositoryMock
            ->expects($this->once())
            ->method("findForUserLocked")
            ->with($this->customer)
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
            $this->merchant,
            $this->uuid,
            1000,
            "550e8400-e29b-41d4-a716-446655440000"
        );
        $this->assertSame($this->wallet, $result);
        $this->assertSame(0, $this->wallet->balance);
    }

    public function test_withdraw_does_not_duplicate_transaction(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->with($this->customer)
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
            ->with($this->customer)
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
            $this->merchant,
            $this->uuid,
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
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->with($this->customer)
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
            ->with($this->customer)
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
            $this->merchant,
            $this->uuid,
            600,
            "550e8400-e29b-41d4-a716-446656840000"
        );
    }

    public function test_withdraw_throws_exception_when_idempotency_key_has_different_type(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->with($this->customer)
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
            ->with($this->customer)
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
            $this->merchant,
            $this->uuid,
            500,
            "550e8400-e29b-41d4-a716-446656840000"
        );
    }

    public function test_wallet_not_exist(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->willReturn(null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Insufficient balance.");
        $this->walletService->withdraw(
            $this->merchant,
            $this->uuid,
            500,
            "550e8400-e29b-41d4-a716-446656840000"
        );
    }

    //------------------------------------------------------<show>----------------------------------------------------

    public function test_show_returns_customer_wallet(): void
    {
        $this->customer->setRelation('wallet', $this->wallet);
        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $result = $this->walletService->show(
            $this->merchant,
            $this->uuid
        );
        $this->assertSame($this->wallet, $result);
    }

    public function test_show_returns_null_when_customer_has_no_wallet(): void
    {
        $this->customer->setRelation('wallet', null);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $result = $this->walletService->show(
            $this->merchant,
            $this->uuid
        );

        $this->assertNull($result);
    }

    //--------------------------------------------------<transactions>--------------------------------------------------

    public function test_transactions_returns_false_when_wallet_does_not_exist(): void
    {
        $this->repositoryMock
            ->expects($this->once())
            ->method('findCustomerbyMerchant')
            ->with($this->merchant, $this->uuid)
            ->willReturn($this->customer);

        $this->repositoryMock
            ->expects($this->once())
            ->method('findByUser')
            ->with($this->customer)
            ->willReturn(null);

        $this->repositoryMock
            ->expects($this->never())
            ->method('paginateTransactions');

        $result = $this->walletService->transactions(
            $this->merchant,
            $this->uuid
        );

        $this->assertFalse($result);
    }

    public function test_transactions_uses_15_items_per_page(): void
    {
        $paginator = new LengthAwarePaginator([], 0, 15);

        $this->repositoryMock
            ->method('findCustomerbyMerchant')
            ->willReturn($this->customer);

        $this->repositoryMock
            ->method('findByUser')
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
}
