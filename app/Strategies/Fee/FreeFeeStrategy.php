<?php

namespace App\Strategies\Fee;

class FreeFeeStrategy implements FeeStrategyInterface
{
    public function calculate(int $amount, float $value): int
    {
        return $amount;
    }
}
