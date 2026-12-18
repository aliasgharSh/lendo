<?php

namespace Tests\Feature;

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

    //-----------------------------------------------------<helpers>-----------------------------------------------------

    private function walletWithBalance(Merchant $merchant, int $balance, ?string $uuid = null): array
    {
        $uuid ??= (string) Str::uuid();

        $customer = Customer::factory()->create([
            'merchant_id' => $merchant->id,
            'uuid' => $uuid,
        ]);

        $wallet = Wallet::factory()->create([
            'customer_id' => $customer->id,
            'balance' => $balance,
        ]);

        return [$uuid, $wallet];
    }

    private function feeSetting(Merchant $merchant, FeeType $type, float|int $value, bool $active = true): MerchantFeeSetting
    {
        return MerchantFeeSetting::factory()->create([
            'merchant_id' => $merchant->id,
            'type' => $type,
            'value' => $value,
            'is_active' => $active,
        ]);
    }

    //-----------------------------------------------------<deposit>-----------------------------------------------------

    //1:This test checks whether a merchant can deposit funds for a customer who is not yet registered in our system.
    public function test_merchant_can_deposit_money_for_new_customer(): void
    {
        // Arrange
        $merchant = Merchant::factory()->create();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440001']
        )->assertOk();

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
            'type' => 'deposit',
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


        $this->postJson(
            route('deposit', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440003']
        )->assertOk();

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
            'type' => 'deposit',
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

    //7:The same uuid under two different merchants must produce two isolated customers and wallets.
    public function test_same_uuid_under_different_merchants_gets_isolated_wallets(): void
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
            'type' => 'deposit',
        ]);
    }

    //8:A zero amount must be rejected and nothing must be written.
    public function test_deposit_rejects_non_positive_amount(): void
    {
        $merchant = Merchant::factory()->create();
        $this->actingAs($merchant, 'sanctum');

        foreach ([0, -100] as $amount) {
            $this->postJson(
                route('deposit', ['uuid' => (string) Str::uuid()]),
                ['amount' => $amount],
                ['Idempotency-Key' => (string) Str::uuid()]
            )->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //9:Reusing an Idempotency-Key with a different amount must be rejected.
    public function test_reusing_idempotency_key_with_different_amount_on_deposit_is_rejected(): void
    {
        $merchant = Merchant::factory()->create();
        $uuid = (string) Str::uuid();
        $headers = ['Idempotency-Key' => (string) Str::uuid()];

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(route('deposit', ['uuid' => $uuid]), ['amount' => 50000], $headers)->assertOk();

        // کد وضعیت را مطابق mapping کنترلرت تنظیم کن (احتمالاً 409)
        $this->postJson(route('deposit', ['uuid' => $uuid]), ['amount' => 60000], $headers)
            ->assertStatus(Response::HTTP_CONFLICT);

        $customer = $merchant->customers()->where('uuid', $uuid)->firstOrFail();

        $this->assertDatabaseHas('wallets', [
            'customer_id' => $customer->id,
            'balance' => 50000,
        ]);
        $this->assertDatabaseCount('wallet_transactions', 1);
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
            'message' => 'Wallet information retrieved successfully.',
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
            'message' => 'Wallet information retrieved successfully.',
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
            'message' => 'Wallet information retrieved successfully.',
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

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'customer_id' => $customer->id,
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
        $response->assertStatus(Response::HTTP_BAD_REQUEST);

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
            'type' => 'withdrawal',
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
        $response->assertStatus(Response::HTTP_BAD_REQUEST);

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

    //6:A fixed fee is added on top of the requested amount.
    public function test_withdraw_with_fixed_fee_deducts_amount_plus_fee(): void
    {
        $merchant = Merchant::factory()->create();
        [$uuid, $wallet] = $this->walletWithBalance($merchant, 100000);
        $setting = $this->feeSetting($merchant, FeeType::FIXED, 500);

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => (string) Str::uuid()]
        )->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 49500,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'type' => TransactionType::WITHDRAWAL->value,
            'amount' => 50000,
            'fee' => 500,
            'fee_setting_id' => $setting->id,
            'before_balance' => 100000,
            'after_balance' => 49500,
        ]);
    }

    //7:A percentage fee is calculated from the requested amount.
    public function test_withdraw_with_percentage_fee_deducts_amount_plus_fee(): void
    {
        $merchant = Merchant::factory()->create();
        [$uuid, $wallet] = $this->walletWithBalance($merchant, 100000);
        $this->feeSetting($merchant, FeeType::PERCENTAGE, 2);

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => (string) Str::uuid()]
        )->assertOk();

        // 2% of 50000 = 1000
        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 49000,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'amount' => 50000,
            'fee' => 1000,
        ]);
    }

    //8:The balance covers the amount but not the fee.
    public function test_withdraw_fails_when_balance_covers_amount_but_not_fee(): void
    {
        $merchant = Merchant::factory()->create();
        [$uuid, $wallet] = $this->walletWithBalance($merchant, 50000);
        $this->feeSetting($merchant, FeeType::FIXED, 500);

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(
            route('withdraw', ['uuid' => $uuid]),
            ['amount' => 50000],
            ['Idempotency-Key' => (string) Str::uuid()]
        )->assertStatus(Response::HTTP_BAD_REQUEST);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 50000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    //9:An inactive fee setting must not charge any fee.
    public function test_withdraw_ignores_inactive_fee_setting(): void
    {
        $merchant = Merchant::factory()->create();
        [$uuid, $wallet] = $this->walletWithBalance($merchant, 100000);
        $this->feeSetting($merchant, FeeType::FIXED, 500, active: false);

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

        // اگه تصمیم گرفتی برای کارمزد صفر fee_setting_id برابر null ذخیره بشه، اینجا assert اضافه کن
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'fee' => 0,
        ]);
    }

    //10:A duplicate withdraw request must not deduct twice.
    public function test_duplicate_withdraw_request_does_not_deduct_twice(): void
    {
        $merchant = Merchant::factory()->create();
        [$uuid, $wallet] = $this->walletWithBalance($merchant, 100000);
        $headers = ['Idempotency-Key' => (string) Str::uuid()];

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(route('withdraw', ['uuid' => $uuid]), ['amount' => 30000], $headers)->assertOk();
        $this->postJson(route('withdraw', ['uuid' => $uuid]), ['amount' => 30000], $headers)->assertOk();

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 70000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    //11:Reusing an Idempotency-Key with a different amount must be rejected.
    public function test_reusing_idempotency_key_with_different_amount_on_withdraw_is_rejected(): void
    {
        $merchant = Merchant::factory()->create();
        [$uuid, $wallet] = $this->walletWithBalance($merchant, 100000);
        $headers = ['Idempotency-Key' => (string) Str::uuid()];

        $this->actingAs($merchant, 'sanctum');

        $this->postJson(route('withdraw', ['uuid' => $uuid]), ['amount' => 30000], $headers)->assertOk();

        // کد وضعیت را مطابق mapping کنترلرت تنظیم کن (احتمالاً 409)
        $this->postJson(route('withdraw', ['uuid' => $uuid]), ['amount' => 40000], $headers)
            ->assertStatus(Response::HTTP_CONFLICT);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 70000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    //12:Invalid amounts must be rejected and the balance must not change.
    public function test_withdraw_rejects_invalid_amount(): void
    {
        $merchant = Merchant::factory()->create();
        [$uuid, $wallet] = $this->walletWithBalance($merchant, 100000);

        $this->actingAs($merchant, 'sanctum');

        foreach ([0, -100, 'abc', null] as $amount) {
            $this->postJson(
                route('withdraw', ['uuid' => $uuid]),
                ['amount' => $amount],
                ['Idempotency-Key' => (string) Str::uuid()]
            )->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance' => 100000,
        ]);

        $this->assertDatabaseCount('wallet_transactions', 0);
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
            'message' => 'No transactions found.',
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
            'type' => 'deposit',
            'amount' => 1000,
            'before_balance' => 0,
            'after_balance' => 1000,
        ]);

        $response = $this->actingAs($merchant, 'sanctum')
            ->getJson(route('transactions', ['uuid' => $uuid]));

        $response->assertOk();

        $response->assertJson([
            'success' => true,
            'message' => 'Transactions retrieved successfully',
            'data' => [
                [
                    'type' => 'deposit',
                    'amount' => 1000,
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
            'type' => 'deposit',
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
            'message' => 'No transactions found.',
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
            'type' => 'deposit',
            'amount' => 1000,
        ]);
    }
}
