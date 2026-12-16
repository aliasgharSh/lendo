<?php

namespace App\Services;

use App\Enums\FeeType;
use App\Models\MerchantFeeSetting;
use App\Strategies\Fee\FixedFeeStrategy;
use App\Strategies\Fee\FreeFeeStrategy;
use App\Strategies\Fee\PercentageFeeStrategy;
use InvalidArgumentException;

class FeeCalculator
{
    public function calculator(?MerchantFeeSetting $feeSetting, int $amount): int
    {
        if (!$feeSetting || !$feeSetting->is_active) {
            return $amount;
        }
        $strategy = match ($feeSetting->type) {
            FeeType::FREE => new  FreeFeeStrategy,
            FeeType::FIXED => new FixedFeeStrategy,
            FeeType::PERCENTAGE => new PercentageFeeStrategy,
            default => throw new InvalidArgumentException('Invalid fee type.'),
        };
        return $strategy->calculate(
            $amount,
            (float) $feeSetting->value
        );
    }
}
