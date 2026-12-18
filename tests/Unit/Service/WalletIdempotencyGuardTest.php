<?php

namespace Tests\Unit\Services;

use App\Enums\TransactionType;
use App\Exceptions\IdempotencyConflictException;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Repositories\WalletRepository;
use App\Services\WalletIdempotencyGuard;
use Mockery;
use Tests\TestCase;

class WalletIdempotencyGuardTest extends TestCase
{
    public function test_returns_null_for_new_key(): void
    {
        $this->assertNull($this->check(null, 500, TransactionType::DEPOSIT));
    }

    public function test_returns_existing_transaction_for_same_request(): void
    {
        $existing = $this->transaction();

        $this->assertSame($existing, $this->check($existing, 500, TransactionType::DEPOSIT));
    }

    public function test_throws_when_amount_differs(): void
    {
        $this->expectException(IdempotencyConflictException::class);

        $this->check($this->transaction(), 600, TransactionType::DEPOSIT);
    }

    public function test_throws_when_type_differs(): void
    {
        $this->expectException(IdempotencyConflictException::class);

        $this->check($this->transaction(), 500, TransactionType::WITHDRAWAL);
    }

    private function transaction(): WalletTransaction
    {
        return (new WalletTransaction())->forceFill([
            'amount' => 500,
            'type'   => TransactionType::DEPOSIT,
        ]);
    }

    private function check(?WalletTransaction $existing, int $amount, TransactionType $type): ?WalletTransaction
    {
        $wallet = new Wallet();
        $repository = Mockery::mock(WalletRepository::class);
        $repository->shouldReceive('findTransactionByIdempotencyKey')
            ->once()->with($wallet, 'key-1')->andReturn($existing);

        return (new WalletIdempotencyGuard($repository))->check($wallet, 'key-1', $amount, $type);
    }
}
