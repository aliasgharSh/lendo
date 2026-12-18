<?php

namespace Database\Factories;

use App\Enums\FeeType;
use App\Models\Merchant;
use Illuminate\Database\Eloquent\Factories\Factory;

class MerchantFeeSettingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'merchant_id' => Merchant::factory(),
            'type' => FeeType::FIXED,
            'value' => 500,
            'is_active' => true,
        ];
    }

    public function free(): static
    {
        return $this->state(fn () => [
            'type' => FeeType::FREE,
            'value' => 0,
        ]);
    }

    public function fixed(float|int $value = 500): static
    {
        return $this->state(fn () => [
            'type' => FeeType::FIXED,
            'value' => $value,
        ]);
    }

    public function percentage(float|int $value = 2): static
    {
        return $this->state(fn () => [
            'type' => FeeType::PERCENTAGE,
            'value' => $value,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
