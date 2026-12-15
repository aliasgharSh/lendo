<?php

namespace App\Strategies\Fee;

class PercentageFeeStrategy implements FeeStrategyInterface
{
    public function calculate(int $amount, float $value): int
    {
        $fee = round(($amount * $value) / 100);

        return $amount + (int) $fee;
    }
}
