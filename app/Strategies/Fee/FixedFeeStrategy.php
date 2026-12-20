<?php

namespace App\Strategies\Fee;

class FixedFeeStrategy implements FeeStrategyInterface
{
    public function calculate(int $amount, float $value): int
    {
        return $amount + (int) $value;
    }
}
