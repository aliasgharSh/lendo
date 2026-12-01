<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class WalletTest extends TestCase
{
    use RefreshDatabase;

    //<--------------------------------------------deposit-------------------------------------------->

    public function test_user_can_deposit_money(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->create([
            'user_id' => $user->id,
            'balance' => 100000,
        ]);
        $this->actingAs($user);
        $this->postJson(
            route('deposit'),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440000']
        )->assertOk();

        $this->assertDatabaseHas("wallets", [
            'id' => $wallet->id,
            'balance' => 150000,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'type' => 'deposit',
            'amount' => 50000,
            'before_balance' => 100000,
            'after_balance' => 150000,
            'idempotency_key' => '550e8400-e29b-41d4-a716-446655440000',
        ]);
    }

    public function test_deposit_creates_wallet_if_not_exists(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postJson(
            route('deposit'),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440000']
        )->assertOk();

        $this->assertDatabaseHas("wallets", [
            'user_id' => $user->id,
            'balance' => 50000,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $user->wallet->id,
            'type' => 'deposit',
            'amount' => 50000,
            'before_balance' => 0,
            'after_balance' => 50000,
            'idempotency_key' => '550e8400-e29b-41d4-a716-446655440000',
        ]);
    }

    //If the wallet already exists, update that same wallet.
    public function test_deposit_updates_existing_wallet(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->create([
            'user_id' => $user->id,
            'balance' => 100000,
        ]);
        $walletCount = Wallet::count();
        $this->actingAs($user);

        $this->postJson(
            route('deposit'),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440000']
        )->assertOk();

        $this->assertDatabaseHas("wallets", [
            'id' => $wallet->id,
            'user_id' => $user->id,
            'balance' => 150000,
        ]);
        $this->assertDatabaseCount('wallets', $walletCount);
    }


    //
    public function test_deposit_need_idenpotency_key(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->create([
            'user_id' => $user->id,
            'balance' => 100000,
        ]);
        $this->actingAs($user);
        $response = $this->postJson(
            route('deposit'),
            ['amount' => 50000],
        );
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
        $response->assertJson([
            'success' => false,
            'message' => 'A valid Idempotency-Key header (UUID) is required.',
        ]);
    }
    //A user who is not logged in wants to make a deposit.
    public function test_guest_cannot_deposit(): void
    {
        $user = User::factory()->create();
        $response = $this->postJson(
            route('deposit'),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440000'],
        );
        $response->assertStatus(Response::HTTP_UNAUTHORIZED); //401
        $response->assertJson(["message" => "Unauthenticated."]);
    }


    //<--------------------------------------------show-------------------------------------------->

    //Users who do not have a wallet will be shown a zero amount.
    public function test_user_without_wallet_can_view_wallet(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $response = $this->getJson(route("show"));
        $response->assertStatus(Response::HTTP_OK);
        $response->assertJson([
            'success' => true,
            'message' => 'Wallet information retrieved successfully.',
            'data' => [
                'balance' => 0,
            ],
        ]);
    }
    //For users who have a wallet, their wallet information will be returned to them.
    public function test_user_with_wallet_can_view_wallet(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->create([
            'user_id' => $user->id,
            'balance' => 100000,
            'created_at' => now(),
        ]);
        $this->actingAs($user);
        $response = $this->getJson(route("show"));
        $response->assertStatus(Response::HTTP_OK);
        $response->assertJson([
            'success' => true,
            'message' => 'Wallet information retrieved successfully.',
            'data' => ['balance' => 100000, "created_at" => $wallet->created_at->format('Y/m/d H:i:s')],
        ]);
    }

    public function test_guest_cannot_view_wallet()
    {
        $user = User::factory()->create();

        $wallet = Wallet::factory()->create([
            'user_id' => $user->id,
            'balance' => 100000,
        ]);
        $response = $this->getJson(route("show"));
        $response->assertStatus(401);
        $response->assertJson(["message" => "Unauthenticated."]);
    }
    //<--------------------------------------------withdraw-------------------------------------------->
    public function test_user_can_withdraw_money(): void
    {
        $user = User::factory()->create();

        $wallet = Wallet::factory()->create([
            'user_id' => $user->id,
            'balance' => 100000,
        ]);
        $this->actingAs($user);

        $this->postJson(
            route('withdraw'),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440000']
        )->assertOk();

        $this->assertDatabaseHas("wallets", [
            'id' => $wallet->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'type' => 'withdrawal',
            'amount' => 50000,
            'before_balance' => 100000,
            'after_balance' => 50000,
            'idempotency_key' => '550e8400-e29b-41d4-a716-446655440000',
        ]);
    }

    //
    public function test_withdraw_need_idenpotency_key(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);
        $response = $this->postJson(
            route('withdraw'),
            ['amount' => 50000],
        );

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $response->assertJson([
            'success' => false,
            'message' => 'A valid Idempotency-Key header (UUID) is required.',
        ]);
    }

    //
    public function test_guest_cannot_withdraw()
    {
        $response = $this->postJson(
            route('withdraw'),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440000']
        );
        $response->assertStatus(Response::HTTP_UNAUTHORIZED);
        $response->assertJson(["message" => "Unauthenticated."]);
    }

    public function test_withdraw_fails_with_insufficient_balance()
    {
        $user = User::factory()->create();

        Wallet::factory()->create([
            'user_id' => $user->id,
            'balance' => 1000,
        ]);
        $this->actingAs($user);

        $response = $this->postJson(
            route('withdraw'),
            ['amount' => 1200],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440000']
        );

        $response->assertStatus(400);

        $response->assertJson([
            'success' => false,
            'message' => 'Insufficient balance',
        ]);
    }
    //<--------------------------------------------transactions-------------------------------------------->
    public function test_user_without_wallet_can_view_transactions(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $response = $this->getJson(route("transactions"));
        $response->assertStatus(Response::HTTP_OK);
        $response->assertJson([
            'success' => true,
            'message' => 'No transactions found.',
        ]);
    }

    public function test_user_can_see_his_wallet_transactions(): void
    {
        $user = User::factory()->create();

        $wallet = Wallet::factory()->create([
            'user_id' => $user->id,
            'balance' => 1000,
            'created_at' => now(),
        ]);

        $transaction = WalletTransaction::factory()->create([
            'wallet_id' => $wallet->id,
            'type' => "deposit",
            'amount' => 1000,
            'before_balance' => 0,
            'after_balance' => 1000,
        ]);

        $response = $this->actingAs($user)->getJson(route('transactions'));

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'message' => 'Transactions retrieved successfully',
            'data' => [
                [
                    'type' => "deposit",
                    'amount' => 1000,
                    'before_balance' => 0,
                    'after_balance' => 1000,
                    'created_at' => $transaction->created_at->format('Y/m/d H:i:s')
                ],
            ]
        ]);
    }

    public function test_guest_cannot_view_transactions()
    {
        $user = User::factory()->create();
        $response = $this->getJson(route("transactions"));
        $response->assertStatus(response::HTTP_UNAUTHORIZED);
        $response->assertJson(["message" => "Unauthenticated."]);
    }
}
