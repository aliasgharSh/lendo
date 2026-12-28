<?php

namespace Tests\Feature;

use App\Enums\ChargeType;
use App\Enums\FeeType;
use App\Enums\TransactionType;
use App\Models\Customer;
use Tests\TestCase;
use App\Models\Merchant;
use App\Models\MerchantFeeSetting;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Str;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\Response;

class WalletControllerTest extends TestCase
{
    use RefreshDatabase;

    //-----------------------------------------------------<deposit>-----------------------------------------------------

    //1:This test checks whether a merchant can deposit funds for a customer who is not yet registered in our system.
    public function test_merchant_can_deposit_money_for_new_customer(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440001']
        );

        // Assert
        $response->assertOk();

        $response->assertJson([
            'success' => true,
            'message' => 'Deposit processed successfully.',
        ]);

        $this->assertDatabaseHas('customers', [
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $customer = $merchant->customers()
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->assertDatabaseHas('wallets', [
            'customer_id' => $customer->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'type' => TransactionType::DEPOSIT->value,
            'amount' => 50000,
            'before_balance' => 0,
            'after_balance' => 50000,
            'idempotency_key' => '550e8400-e29b-41d4-a716-446655440001',
        ]);
    }

    //2:This test checks that the user has been created but does not have a wallet.
    public function test_merchant_can_deposit_money_for_existing_customer(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '7f3a9c21-8d64-4b2e-a751-6c9e0f42d835';
        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);
        $customerCount = Customer::count();

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440002']
        )->assertOk();

        $this->assertDatabaseCount('customers', $customerCount);

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $this->assertDatabaseHas('wallets', [
            'customer_id' => $customer->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'type' => TransactionType::DEPOSIT->value,
            'amount' => 50000,
            'before_balance' => 0,
            'after_balance' => 50000,
            'idempotency_key' => '550e8400-e29b-41d4-a716-446655440002',
        ]);
    }

    //3:This test checks that the vault is only updated.
    public function test_merchant_can_deposit_money_into_existing_wallet(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '7f3a9c21-8d64-4b2e-a751-6c9e0f42d835';
        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);
        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 10000,
        ]);
        $walletCount = Wallet::count();

        $this->actingAs($merchant, 'sanctum');

        $response = $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440003']
        );

        $response->assertOk();

        $response->assertJson([
            'data' => [
                'balance' => 60000,
            ],
        ]);

        $this->assertDatabaseCount('wallets', $walletCount);

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'customer_id' => $customer->id,
            'balance' => 60000,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'type' => TransactionType::DEPOSIT->value,
            'amount' => 50000,
            'before_balance' => 10000,
            'after_balance' => 60000,
            'idempotency_key' => '550e8400-e29b-41d4-a716-446655440003',
        ]);
    }

    //4:A test for the case where `idempotency_key` is not provided
    public function test_deposit_fails_when_idempotency_key_is_missing(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $this->actingAs($merchant, 'sanctum');

        $response = $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 50000],
        );
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
        $response->assertJson([
            'success' => false,
            'message' => 'A valid Idempotency-Key header (UUID) is required.',
        ]);

        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //5:A merchant cannot submit a request without logging in.
    public function test_guest_cannot_deposit(): void
    {
        $response = $this->postJson(
            route('deposit', ['uuid' => '550e8400-e29b-41d4-a716-446655440000']),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440001']
        );

        $response->assertStatus(Response::HTTP_UNAUTHORIZED); //401
        $response->assertJson([
            'message' => 'Unauthenticated.',
        ]);
    }

    //6:A duplicate request should not increase the inventory again.
    public function test_duplicate_deposit_request_does_not_increase_balance_twice(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = (string) Str::uuid();
        $idempotencyKey = (string) Str::uuid();

        $this->actingAs($merchant, 'sanctum');

        $payload = ['amount' => 50000];
        $headers = ['Idempotency-Key' => $idempotencyKey];

        $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            $payload,
            $headers
        )->assertOk();

        $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            $payload,
            $headers
        )->assertOk();

        $customer = $merchant->customers()
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->assertDatabaseHas('wallets', [
            'customer_id' => $customer->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    //7:
    public function test_merchant_cannot_deposit_to_another_merchants_customer_wallet(): void
    {
        // Arrange
        $merchantX = Merchant::factory()->create();
        $merchantY = Merchant::factory()->create();

        $uuid = "550e8400-e29b-41c4-a716-446655440000";

        $customer = Customer::factory()->create([
            'merchant_id' => $merchantX->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 10000,
        ]);

        $this->actingAs($merchantY, 'sanctum');

        // Act
        $response = $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 5000],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        // Assert
        $response->assertOk();

        // بررسی می‌کنیم Wallet مرچنت X تغییر نکرده باشد.
        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'customer_id' => $customer->id,
            'balance' => 10000,
        ]);

        // Customer جدید متعلق به مرچنت Y را پیدا می‌کنیم.
        $customerY = $merchantY->customers()
            ->where('uuid', $uuid)
            ->firstOrFail();

        // بررسی می‌کنیم Wallet مستقل مرچنت Y ساخته شده باشد.
        $this->assertDatabaseHas('wallets', [
            'customer_id' => $customerY->id,
            'balance' => 5000,
        ]);

        //بررسی میکنیم تراکنش دقیقا برای ولت با کاستومر وای اتفاق افتاده باشه
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $customerY->wallet->id,
            'amount' => 5000,
            'type' => TransactionType::DEPOSIT->value,
        ]);
    }

    //8:A deposit with zero amount must be rejected.
    public function test_deposit_fails_when_amount_is_zero(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 0],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        // Assert
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertDatabaseCount('wallets', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //9:A deposit with negative amount must be rejected.
    public function test_deposit_fails_when_amount_is_negative(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $this->actingAs($merchant, 'sanctum');

        $response = $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => -5000],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertDatabaseCount('wallets', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //10:A deposit without amount must be rejected.
    public function test_deposit_fails_when_amount_is_missing(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $this->actingAs($merchant, 'sanctum');

        $response = $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            [],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //11:The idempotency key must be a valid UUID.
    public function test_deposit_fails_when_idempotency_key_is_not_a_uuid(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $this->actingAs($merchant, 'sanctum');

        $response = $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => 'not-a-uuid']
        );

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
        $response->assertJson([
            'success' => false,
            'message' => 'A valid Idempotency-Key header (UUID) is required.',
        ]);

        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //12:Using the same idempotency key with a different amount is a conflict and must not change the balance.
    public function test_deposit_with_same_idempotency_key_and_different_amount_is_rejected(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $idempotencyKey = (string) Str::uuid();

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => $idempotencyKey]
        )->assertOk();

        // Act
        $response = $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 70000],
            ['Idempotency-Key' => $idempotencyKey]
        );

        // Assert
        $response->assertStatus(Response::HTTP_CONFLICT); // اگر Handler کد دیگری برمی‌گرداند همین‌جا عوض کن

        $customer = $merchant->customers()
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->assertDatabaseHas('wallets', [
            'customer_id' => $customer->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    //13:A deposit key cannot be reused for a withdrawal.
    public function test_deposit_idempotency_key_cannot_be_used_for_withdraw(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $idempotencyKey = (string) Str::uuid();

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => $idempotencyKey]
        )->assertOk();

        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => $idempotencyKey]
        );

        $response->assertStatus(Response::HTTP_CONFLICT);

        $customer = $merchant->customers()
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->assertDatabaseHas('wallets', [
            'customer_id' => $customer->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    //14:A deposit never has a fee, even if the merchant has an active fee setting.
    public function test_deposit_does_not_charge_fee(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        MerchantFeeSetting::forceCreate([
            'merchant_id' => $merchant->id,
            'type' => FeeType::FIXED,
            'value' => 500,
            'is_active' => true,
        ]);

        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        // Assert
        $response->assertOk();

        $response->assertJson([
            'data' => [
                'balance' => 50000,
            ],
        ]);

        $this->assertDatabaseCount('wallet_transaction_charges', 0);
    }

    //-----------------------------------------------------<show>-----------------------------------------------------

    //1:The customer is created on demand , A zero balance is displayed to the merchant , No actual wallet is created in the database.
    public function test_merchant_can_view_wallet_with_zero_balance_when_wallet_does_not_exist(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->getJson(
            route('show', ['uuid' => $uuid])
        );

        // Assert
        $response->assertOk();

        $response->assertJson([
            'success' => true,
            'message' => 'Wallet retrieved successfully.',
            'data' => [
                'balance' => 0,
            ],
        ]);

        $customer = $merchant->customers()
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $this->assertDatabaseMissing('wallets', [
            'customer_id' => $customer->id,
        ]);
    }

    //2:
    public function test_merchant_can_view_wallet_when_wallet_exists(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();

        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->getJson(
            route('show', ['uuid' => $uuid])
        );

        // Assert
        $response->assertOk();

        $response->assertJson([
            'success' => true,
            'message' => 'Wallet retrieved successfully.',
            'data' => [
                'balance' => 100000,
            ],
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);
    }

    //3:
    public function test_guest_cannot_view_wallet(): void
    {
        // Act
        $response = $this->getJson(
            route('show', [
                'uuid' => '550e8400-e29b-41d4-a716-446655440000',
            ])
        );

        // Assert
        $response->assertUnauthorized();

        $response->assertJson([
            'message' => 'Unauthenticated.',
        ]);
    }

    //4:A merchant cannot view a wallet belonging to another merchant.
    public function test_merchant_cannot_access_another_merchants_wallet(): void
    {
        $beniix = Merchant::factory()->create();
        $lendo = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $customer = Customer::factory()->create([
            'merchant_id' => $beniix->id,
            'uuid' => $uuid,
        ]);
        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);
        $this->actingAs($lendo, 'sanctum');

        // Act
        $response = $this->getJson(
            route('show', ['uuid' => $uuid])
        );

        // Assert
        $response->assertOk();

        $response->assertJson([
            'success' => true,
            'message' => 'Wallet retrieved successfully.',
            'data' => [
                'balance' => 0,
            ],
        ]);

        // Merchant lendo should not access Merchant beniix's customer.
        $this->assertDatabaseHas('customers', [
            'merchant_id' => $beniix->id,
            'uuid' => $uuid,
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        // Merchant lendo should have a separate customer.
        $this->assertDatabaseHas('customers', [
            'merchant_id' => $lendo->id,
            'uuid' => $uuid,
        ]);
    }

    //-----------------------------------------------------<withdraw>-----------------------------------------------------

    //1:
    public function test_merchant_can_withdraw_money_from_customer_wallet(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();

        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440000']
        );

        // Assert
        $response->assertOk();

        $response->assertJson([
            'success' => true,
            'message' => 'Withdrawal processed successfully.',
            'data' => [
                'requested_amount' => 50000,
                'fee' => 0,
                'remaining_balance' => 50000,
            ],
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'customer_id' => $customer->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'type' => TransactionType::WITHDRAWAL->value,
            'amount' => 50000,
            'before_balance' => 100000,
            'after_balance' => 50000,
            'idempotency_key' => '550e8400-e29b-41d4-a716-446655440000',
        ]);

        // مرچنت کارمزد ندارد
        $this->assertDatabaseCount('wallet_transaction_charges', 0);
    }

    //2:
    public function test_withdraw_requires_idempotency_key(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = (string) Str::uuid();

        $this->actingAs($merchant, 'sanctum');

        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000]
        );

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $response->assertJson([
            'success' => false,
            'message' => 'A valid Idempotency-Key header (UUID) is required.',
        ]);
    }

    //3:
    public function test_guest_cannot_withdraw(): void
    {
        $uuid = (string) Str::uuid();

        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440000']
        );

        $response->assertStatus(Response::HTTP_UNAUTHORIZED);

        $response->assertJson([
            'message' => 'Unauthenticated.',
        ]);
    }

    //4:
    public function test_withdraw_fails_with_insufficient_balance(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = (string) Str::uuid();

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 1000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 1200],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440000']
        );

        // Assert
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $response->assertJson([
            'success' => false,
            'message' => 'Insufficient balance.',
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'customer_id' => $customer->id,
            'balance' => 1000,
        ]);

        $this->assertDatabaseMissing('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'type' => TransactionType::WITHDRAWAL->value,
        ]);
    }

    //5:
    public function test_merchant_cannot_withdraw_from_another_merchants_customer_wallet(): void
    {
        $beniix = Merchant::factory()->create();
        $lendo = Merchant::factory()->create();
        $uuid = "550e8400-e29b-41c4-a718-446655440000";

        //Benix Customer
        $customer = Customer::factory()->create([
            'merchant_id' => $beniix->id,
            'uuid' => $uuid,
        ]);

        //Benix Customer Wallet
        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 10000,
        ]);

        //lendo login
        $this->actingAs($lendo, 'sanctum');

        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 5000],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        // برداشت نباید موفق باشد.
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        // The balance of the Beniix customer's wallet must not change.
        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'customer_id' => $customer->id,
            'balance' => 10000,
        ]);

        // The customer must be created for Lendo.
        $customerLendo = $lendo->customers()
            ->where('uuid', $uuid)
            ->firstOrFail();

        // A wallet should not have been created for the Lendo customer.
        $this->assertDatabaseMissing('wallets', [
            'customer_id' => $customerLendo->id,
        ]);

        //No transactions have been recorded.
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //6:A withdraw with zero amount must be rejected.
    public function test_withdraw_fails_when_amount_is_zero(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 10000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 0],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        // Assert
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 10000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //7:A withdraw with negative amount must be rejected.
    public function test_withdraw_fails_when_amount_is_negative(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 10000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => -5000],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 10000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //8:The merchant can withdraw the entire balance.
    public function test_merchant_can_withdraw_entire_balance(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 10000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 10000],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        // Assert
        $response->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 0,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'type' => TransactionType::WITHDRAWAL->value,
            'amount' => 10000,
            'before_balance' => 10000,
            'after_balance' => 0,
        ]);
    }

    //9:The customer exists but has no wallet yet, so the withdraw fails and no wallet is created.
    public function test_withdraw_fails_when_customer_has_no_wallet(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 100],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        // Assert
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $response->assertJson([
            'success' => false,
            'message' => 'Insufficient balance.',
        ]);

        $this->assertDatabaseMissing('wallets', [
            'customer_id' => $customer->id,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //10:A duplicate request should not decrease the balance again.
    public function test_duplicate_withdraw_request_does_not_decrease_balance_twice(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $idempotencyKey = (string) Str::uuid();

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        $payload = ['amount' => 30000];
        $headers = ['Idempotency-Key' => $idempotencyKey];

        // Act
        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            $payload,
            $headers
        )->assertOk();

        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            $payload,
            $headers
        )->assertOk();

        // Assert
        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 70000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    //11:Using the same idempotency key with a different amount is a conflict.
    public function test_withdraw_with_same_idempotency_key_and_different_amount_is_rejected(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $idempotencyKey = (string) Str::uuid();

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 30000],
            ['Idempotency-Key' => $idempotencyKey]
        )->assertOk();

        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 40000],
            ['Idempotency-Key' => $idempotencyKey]
        );

        $response->assertStatus(Response::HTTP_CONFLICT);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 70000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    //-----------------------------------------------------<withdraw with fee>-----------------------------------------------------

    //1:Fixed fee: amount + fee is deducted, the transaction keeps the requested amount and the fee is saved as a separate charge.
    public function test_withdraw_with_fixed_fee_deducts_amount_plus_fee_and_records_charge(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $idempotencyKey = '550e8400-e29b-41d4-a716-446655440005';

        $feeSetting = MerchantFeeSetting::forceCreate([
            'merchant_id' => $merchant->id,
            'operation' => TransactionType::WITHDRAWAL,
            'type' => FeeType::FIXED,
            'value' => 500,
            'is_active' => true,
        ]);

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => $idempotencyKey]
        );

        // Assert
        $response->assertOk();

        $response->assertJson([
            "message" => "Withdrawal processed successfully.",
            'data' => [
                'requested_amount' => 50000,
                'fee' => 500,
                'remaining_balance' => 49500,
            ],
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 49500,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'type' => TransactionType::WITHDRAWAL->value,
            'amount' => 50000, // مبلغ درخواستی مشتری
            'before_balance' => 100000,
            'after_balance' => 49500,
            'idempotency_key' => $idempotencyKey,
        ]);

        $transaction = WalletTransaction::where('idempotency_key', $idempotencyKey)->firstOrFail();

        $this->assertDatabaseCount('wallet_transaction_charges', 1);

        $this->assertDatabaseHas('wallet_transaction_charges', [
            'wallet_transaction_id' => $transaction->id,
            'type' => ChargeType::Fee->value,
            'amount' => 500,
            'fee_setting_id' => $feeSetting->id,
        ]);
    }

    //2:Percentage fee: 2% of 50000 is 1000.
    public function test_withdraw_with_percentage_fee_deducts_amount_plus_fee(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $idempotencyKey = '550e8400-e29b-41d4-a716-446655440005';


        $feeSetting = MerchantFeeSetting::forceCreate([
            'merchant_id' => $merchant->id,
            'operation' => TransactionType::WITHDRAWAL,
            'type' => FeeType::PERCENTAGE,
            'value' => 2,
            'is_active' => true,
        ]);

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => $idempotencyKey]
        );

        $response->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 49000,
        ]);

        $transaction = WalletTransaction::where('idempotency_key', $idempotencyKey)->firstOrFail();

        $this->assertDatabaseHas('wallet_transaction_charges', [
            'wallet_transaction_id' => $transaction->id,
            'type' => ChargeType::Fee->value,
            'amount' => 1000,
            'fee_setting_id' => $feeSetting->id,
        ]);
    }

    //3:
    public function test_withdraw_without_fee_setting_does_not_charge_fee(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => (string) Str::uuid()]
        )->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseCount('wallet_transaction_charges', 0);
    }

    //4:An inactive fee setting is ignored.
    public function test_withdraw_ignores_inactive_fee_setting(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        MerchantFeeSetting::forceCreate([
            'merchant_id' => $merchant->id,
            'type' => FeeType::FIXED,
            'value' => 500,
            'is_active' => false,
        ]);

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => (string) Str::uuid()]
        )->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseCount('wallet_transaction_charges', 0);
    }

    //5:The balance covers the amount but not amount + fee.
    public function test_withdraw_fails_when_balance_does_not_cover_amount_plus_fee(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $feeSetting = MerchantFeeSetting::forceCreate([
            'merchant_id' => $merchant->id,
            'operation' => TransactionType::WITHDRAWAL->value,
            'type' => FeeType::FIXED->value,
            'value' => 500,
            'is_active' => true,
        ]);

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 50000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        // Act
        $response = $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => (string) Str::uuid()]
        );

        // Assert
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $response->assertJson([
            'success' => false,
            'message' => 'Insufficient balance.',
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('wallet_transaction_charges', 0);
    }

    //6:amount + fee is exactly equal to the balance.
    public function test_withdraw_succeeds_when_amount_plus_fee_equals_balance(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        MerchantFeeSetting::forceCreate([
            'merchant_id' => $merchant->id,
            'operation' => TransactionType::WITHDRAWAL->value,
            'type' => FeeType::FIXED->value,
            'value' => 500,
            'is_active' => true,
        ]);

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 50500,
        ]);

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => (string) Str::uuid()]
        )->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 0,
        ]);

        $this->assertDatabaseCount('wallet_transaction_charges', 1);
    }

    //7:A duplicate request should not charge the fee twice.
    public function test_duplicate_withdraw_request_with_fee_charges_only_once(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $idempotencyKey = (string) Str::uuid();

        MerchantFeeSetting::forceCreate([
            'merchant_id' => $merchant->id,
            'operation' => TransactionType::WITHDRAWAL->value,
            'type' => FeeType::FIXED->value,
            'value' => 500,
            'is_active' => true,
        ]);

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        $this->actingAs($merchant, 'sanctum');

        $payload = ['amount' => 30000];
        $headers = ['Idempotency-Key' => $idempotencyKey];

        // Act
        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            $payload,
            $headers
        )->assertOk();

        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            $payload,
            $headers
        )->assertOk();

        // Assert
        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 69500,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseCount('wallet_transaction_charges', 1);
    }

    //8:The fee setting of another merchant must not be applied.
    public function test_fee_setting_of_another_merchant_is_not_applied(): void
    {
        // Arrange
        $beniix = Merchant::factory()->create();
        $lendo = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        // فقط beniix کارمزد دارد
        MerchantFeeSetting::forceCreate([
            'merchant_id' => $beniix->id,
            'type' => FeeType::FIXED,
            'value' => 500,
            'is_active' => true,
        ]);

        $customer = Customer::factory()->create([
            'merchant_id' => $lendo->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 100000,
        ]);

        $this->actingAs($lendo, 'sanctum');

        // Act
        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => (string) Str::uuid()]
        )->assertOk();

        // Assert
        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseCount('wallet_transaction_charges', 0);
    }

    //<--------------------------------------------transactions-------------------------------------------->

    // 1: Merchant can view transactions when customer has no wallet
    public function test_merchant_can_view_transactions_when_customer_has_no_wallet(): void
    {
        $merchant = Merchant::factory()->create();

        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $this->actingAs($merchant, 'sanctum');

        $response = $this->getJson(
            route('transactions', ['uuid' => $uuid])
        );

        $response->assertOk();

        $response->assertJson([
            'success' => true,
            'message' => 'No transaction found',
        ]);

        // Customer توسط middleware ساخته می‌شود، اما Wallet نباید ساخته شود.
        $this->assertDatabaseHas('customers', [
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $customer = Customer::where('merchant_id', $merchant->id)
            ->where('uuid', $uuid)
            ->first();

        $this->assertDatabaseMissing('wallets', [
            'customer_id' => $customer->id,
        ]);
    }

    // 2: The merchant can view customer transactions.
    public function test_merchant_can_see_customer_wallet_transactions(): void
    {
        $merchant = Merchant::factory()->create();

        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 1000,
        ]);

        $transaction = WalletTransaction::factory()->create([
            'wallet_id' => $wallet->id,
            'type' => TransactionType::DEPOSIT->value,
            'amount' => 1000,
            'before_balance' => 0,
            'after_balance' => 1000,
        ]);

        $response = $this->actingAs($merchant, 'sanctum')
            ->getJson(route('transactions', ['uuid' => $uuid]));

        $response->assertOk();

        $response->assertJson([
            'success' => true,
            'message' => 'Transactions retrieved successfully.',
            'data' => [
                [
                    'type' => 'deposit',
                    'amount' => 1000,
                    'fee' => 0,
                    'before_balance' => 0,
                    'after_balance' => 1000,
                    'created_at' => $transaction->created_at->format('Y/m/d H:i:s'),
                ],
            ],
        ]);
    }

    // 3: Guest cannot view transactions
    public function test_guest_cannot_view_transactions(): void
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $response = $this->getJson(
            route('transactions', ['uuid' => $uuid])
        );

        $response->assertStatus(Response::HTTP_UNAUTHORIZED);

        $response->assertJson([
            'message' => 'Unauthenticated.',
        ]);
    }

    //4:
    public function test_merchant_cannot_view_transactions_of_another_merchants_customer(): void
    {
        $merchantA = Merchant::factory()->create();
        $merchantB = Merchant::factory()->create();

        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        // Customer متعلق به مرچنت اول
        $customerA = Customer::factory()->create([
            'merchant_id' => $merchantA->id,
            'uuid' => $uuid,
        ]);

        // Wallet متعلق به مشتری مرچنت اول
        $wallet = Wallet::factory()->create([
            'customer_id' => $customerA->id,
            'balance' => 1000,
        ]);

        // ثبت تراکنش برای کیف پول مرچنت اول
        WalletTransaction::factory()->create([
            'wallet_id' => $wallet->id,
            'type' => TransactionType::DEPOSIT->value,
            'amount' => 1000,
            'before_balance' => 0,
            'after_balance' => 1000,
        ]);

        // احراز هویت با مرچنت دوم
        $response = $this->actingAs($merchantB, 'sanctum')
            ->getJson(route('transactions', ['uuid' => $uuid]));

        $response->assertOk();

        $response->assertJson([
            'success' => true,
            'message' => 'No transaction found',
        ]);

        // مشتری جداگانه برای مرچنت دوم ساخته شده است
        $this->assertDatabaseHas('customers', [
            'merchant_id' => $merchantB->id,
            'uuid' => $uuid,
        ]);

        $customerB = Customer::where('merchant_id', $merchantB->id)
            ->where('uuid', $uuid)
            ->first();

        // برای مشتری مرچنت دوم نباید Wallet ساخته شده باشد
        $this->assertDatabaseMissing('wallets', [
            'customer_id' => $customerB->id,
        ]);

        // تراکنش مرچنت اول همچنان وجود دارد
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'type' => TransactionType::DEPOSIT->value,
            'amount' => 1000,
        ]);
    }

    //5:By default 15 transactions are returned per page.
    public function test_transactions_returns_15_items_per_page_by_default(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 1000,
        ]);

        WalletTransaction::factory()->count(20)->create([
            'wallet_id' => $wallet->id,
        ]);

        $response = $this->actingAs($merchant, 'sanctum')
            ->getJson(route('transactions', ['uuid' => $uuid]));

        $response->assertOk();

        $response->assertJsonCount(15, 'data');
    }

    //6:per_page changes the number of items in each page.
    public function test_transactions_respects_per_page_query(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 1000,
        ]);

        WalletTransaction::factory()->count(20)->create([
            'wallet_id' => $wallet->id,
        ]);

        $response = $this->actingAs($merchant, 'sanctum')
            ->getJson(route('transactions', ['uuid' => $uuid, 'per_page' => 5]));

        $response->assertOk();

        $response->assertJsonCount(5, 'data');
    }

    //7:The newest transaction comes first.
    public function test_transactions_are_returned_newest_first(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => 1000,
        ]);

        WalletTransaction::factory()->create([
            'wallet_id' => $wallet->id,
            'amount' => 111,
            'created_at' => now()->subDay(),
        ]);

        WalletTransaction::factory()->create([
            'wallet_id' => $wallet->id,
            'amount' => 222,
            'created_at' => now(),
        ]);

        $response = $this->actingAs($merchant, 'sanctum')
            ->getJson(route('transactions', ['uuid' => $uuid]));

        $response->assertOk();

        $response->assertJsonPath('data.0.amount', 222);
        $response->assertJsonPath('data.1.amount', 111);
    }
    //<--------------------------------------------transfer-------------------------------------------->
    //1:When everything is already all set.
    public function test_merchant_can_transfer_money_between_customers(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();

        $senderUuid = (string) Str::uuid();
        $recipientUuid = (string) Str::uuid();

        $sender = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $senderUuid,
        ]);

        $recipient = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $recipientUuid,
        ]);

        $senderWallet = Wallet::factory()->create([
            'customer_id' => $sender->id,
            'balance' => 100000,
        ]);

        $recipientWallet = Wallet::factory()->create([
            'customer_id' => $recipient->id,
            'balance' => 20000,
        ]);

        $idempotencyKey = (string) Str::uuid();

        // Act
        $response = $this->actingAs($merchant)
            ->postJson(
                route('transfer', ['uuid' => $senderUuid]),
                [
                    'recipient_uuid' => $recipientUuid,
                    'amount' => 50000,
                ],
                [
                    'Idempotency-Key' => $idempotencyKey,
                ]
            );

        // Assert
        $response->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $senderWallet->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $recipientWallet->id,
            'balance' => 70000,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $senderWallet->id,
            'type' => TransactionType::TRANSFER_OUT->value,
            'amount' => 50000,
            'before_balance' => 100000,
            'after_balance' => 50000,
            'idempotency_key' => $idempotencyKey,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $recipientWallet->id,
            'type' => TransactionType::TRANSFER_IN->value,
            'amount' => 50000,
            'before_balance' => 20000,
            'after_balance' => 70000,
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    //2:When the recipient has neither the item itself nor the voltage for it.
    public function test_transfer_creates_recipient_customer_and_wallet(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();

        $senderUuid = (string) Str::uuid();
        $recipientUuid = (string) Str::uuid();

        $sender = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $senderUuid,
        ]);

        $senderWallet = Wallet::factory()->create([
            'customer_id' => $sender->id,
            'balance' => 100000,
        ]);

        // Act
        $response = $this->actingAs($merchant)
            ->postJson(
                route('transfer', ['uuid' => $senderUuid]),
                [
                    'recipient_uuid' => $recipientUuid,
                    'amount' => 50000,
                ],
                [
                    'Idempotency-Key' => (string) Str::uuid(),
                ]
            );

        // Assert
        $response->assertOk();

        $this->assertDatabaseHas('customers', [
            'merchant_id' => $merchant->id,
            'uuid' => $recipientUuid,
        ]);

        $recipient = Customer::where('merchant_id', $merchant->id)
            ->where('uuid', $recipientUuid)
            ->firstOrFail();

        $this->assertDatabaseHas('wallets', [
            'customer_id' => $recipient->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $senderWallet->id,
            'balance' => 50000,
        ]);
    }

    //3:When there is a fixed fee
    public function test_transfer_with_fixed_fee_deducts_amount_plus_fee(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();

        $senderUuid = (string) Str::uuid();
        $recipientUuid = (string) Str::uuid();

        $sender = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $senderUuid,
        ]);

        $recipient = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $recipientUuid,
        ]);

        $senderWallet = Wallet::factory()->create([
            'customer_id' => $sender->id,
            'balance' => 100000,
        ]);

        $recipientWallet = Wallet::factory()->create([
            'customer_id' => $recipient->id,
            'balance' => 20000,
        ]);

        $feeSetting = MerchantFeeSetting::forceCreate([
            'merchant_id' => $merchant->id,
            'operation' => TransactionType::TRANSFER->value,
            'type' => FeeType::FIXED->value,
            'value' => 500,
            'is_active' => true,
        ]);

        $idempotencyKey = (string) Str::uuid();

        // Act
        $response = $this->actingAs($merchant)
            ->postJson(
                route('transfer', ['uuid' => $senderUuid]),
                [
                    'recipient_uuid' => $recipientUuid,
                    'amount' => 50000,
                ],
                [
                    'Idempotency-Key' => $idempotencyKey,
                ]
            );

        // Assert
        $response->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $senderWallet->id,
            'balance' => 49500,
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $recipientWallet->id,
            'balance' => 70000,
        ]);

        $senderTransaction = WalletTransaction::where(
            'idempotency_key',
            $idempotencyKey
        )->where('wallet_id', $senderWallet->id)->firstOrFail();

        $this->assertDatabaseHas('wallet_transaction_charges', [
            'wallet_transaction_id' => $senderTransaction->id,
            'type' => ChargeType::Fee->value,
            'amount' => 500,
            'fee_setting_id' => $feeSetting->id,
        ]);
    }

    //4:When the fee is a percentage
    public function test_transfer_with_percentage_fee_deducts_amount_plus_fee(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();

        $senderUuid = (string) Str::uuid();
        $recipientUuid = (string) Str::uuid();

        $sender = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $senderUuid,
        ]);

        $recipient = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $recipientUuid,
        ]);

        $senderWallet = Wallet::factory()->create([
            'customer_id' => $sender->id,
            'balance' => 100000,
        ]);

        $recipientWallet = Wallet::factory()->create([
            'customer_id' => $recipient->id,
            'balance' => 0,
        ]);

        $feeSetting = MerchantFeeSetting::forceCreate([
            'merchant_id' => $merchant->id,
            'operation' => TransactionType::TRANSFER->value,
            'type' => FeeType::PERCENTAGE->value,
            'value' => 2,
            'is_active' => true,
        ]);

        $idempotencyKey = (string) Str::uuid();

        // Act
        $response = $this->actingAs($merchant)
            ->postJson(
                route('transfer', ['uuid' => $senderUuid]),
                [
                    'recipient_uuid' => $recipientUuid,
                    'amount' => 50000,
                ],
                [
                    'Idempotency-Key' => $idempotencyKey,
                ]
            );

        // Assert
        $response->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $senderWallet->id,
            'balance' => 49000,
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $recipientWallet->id,
            'balance' => 50000,
        ]);

        $transaction = WalletTransaction::where(
            'wallet_id',
            $senderWallet->id
        )->where('idempotency_key', $idempotencyKey)->firstOrFail();

        $this->assertDatabaseHas('wallet_transaction_charges', [
            'wallet_transaction_id' => $transaction->id,
            'type' => ChargeType::Fee->value,
            'amount' => 1000,
            'fee_setting_id' => $feeSetting->id,
        ]);
    }

    //5:
    public function test_merchant_cannot_transfer_to_same_customer(): void
    {
        $merchant = Merchant::factory()->create();

        $uuid = (string) Str::uuid();

        Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $response = $this->actingAs($merchant)
            ->postJson(
                route('transfer', ['uuid' => $uuid]),
                [
                    'recipient_uuid' => $uuid,
                    'amount' => 50000,
                ],
                [
                    'Idempotency-Key' => (string) Str::uuid(),
                ]
            );

        $response->assertUnprocessable();
    }

    //6:
    public function test_transfer_fails_when_balance_is_insufficient(): void
    {
        $merchant = Merchant::factory()->create();

        $senderUuid = (string) Str::uuid();
        $recipientUuid = (string) Str::uuid();

        $sender = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $senderUuid,
        ]);

        $recipient = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $recipientUuid,
        ]);

        $senderWallet = Wallet::factory()->create([
            'customer_id' => $sender->id,
            'balance' => 10000,
        ]);

        $recipientWallet = Wallet::factory()->create([
            'customer_id' => $recipient->id,
            'balance' => 5000,
        ]);

        $response = $this->actingAs($merchant)
            ->postJson(
                route('transfer', ['uuid' => $senderUuid]),
                [
                    'recipient_uuid' => $recipientUuid,
                    'amount' => 50000,
                ],
                [
                    'Idempotency-Key' => (string) Str::uuid(),
                ]
            );

        $response->assertUnprocessable();

        $this->assertDatabaseHas('wallets', [
            'id' => $senderWallet->id,
            'balance' => 10000,
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $recipientWallet->id,
            'balance' => 5000,
        ]);
    }

    //7:
    public function test_duplicate_transfer_request_does_not_transfer_twice(): void
    {
        $merchant = Merchant::factory()->create();

        $senderUuid = (string) Str::uuid();
        $recipientUuid = (string) Str::uuid();

        $sender = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $senderUuid,
        ]);

        $recipient = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $recipientUuid,
        ]);

        $senderWallet = Wallet::factory()->create([
            'customer_id' => $sender->id,
            'balance' => 100000,
        ]);

        $recipientWallet = Wallet::factory()->create([
            'customer_id' => $recipient->id,
            'balance' => 0,
        ]);

        $headers = [
            'Idempotency-Key' => (string) Str::uuid(),
        ];

        $payload = [
            'recipient_uuid' => $recipientUuid,
            'amount' => 50000,
        ];

        $this->actingAs($merchant)
            ->postJson(route('transfer', ['uuid' => $senderUuid]), $payload, $headers)
            ->assertOk();

        $this->actingAs($merchant)
            ->postJson(route('transfer', ['uuid' => $senderUuid]), $payload, $headers)
            ->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $senderWallet->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $recipientWallet->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 2);
    }

    public function test_merchant_cannot_transfer_from_another_merchants_customer_wallet(): void
    {
        // Arrange
        $merchantX = Merchant::factory()->create();
        $merchantY = Merchant::factory()->create();

        $senderUuid = '11111111-1111-4111-8111-111111111111';
        $recipientUuid = '550e8400-e29b-41d4-a716-446655440000';

        $customerX = Customer::factory()->create([
            'merchant_id' => $merchantX->id,
            'uuid' => $senderUuid,
        ]);

        $walletX = Wallet::factory()->create([
            'customer_id' => $customerX->id,
            'balance' => 10000,
        ]);

        // Act
        $response = $this->actingAs($merchantY, 'sanctum')
            ->postJson(
                route('transfer', ['uuid' => $senderUuid]),
                ['recipient_uuid' => $recipientUuid, 'amount' => 5000],
                ['Idempotency-Key' => (string) Str::uuid()]
            );

        // Assert
        $response->assertStatus(422);

        $this->assertDatabaseHas('wallets', ['id' => $walletX->id, 'balance' => 10000]);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseMissing('customers', [
            'merchant_id' => $merchantY->id,
            'uuid' => $recipientUuid,
        ]);
    }
}
