<?php

namespace Database\Factories;

use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WalletTransaction>
 */
class WalletTransactionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'wallet_id' => Wallet::factory(),
            'type' => "deposit",
            'amount' => 1,
            'before_balance' => 0,
            'after_balance' => 1,
            'idempotency_key' => fake()->uuid(),
            'created_at' => now()->format('Y/m/d H:i:s'),
        ];
    }
}
