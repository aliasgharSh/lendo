<?php

namespace App\Strategies\Fee;

interface FeeStrategyInterface
{
    public function calculate(int $amount, float $value): int;
}
