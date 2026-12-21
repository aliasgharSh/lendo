<?php

namespace App\DTOs;

use App\Models\Wallet;

class WithdrawalResult
{
    public function __construct(
        public readonly Wallet $wallet,
        public readonly int $requestedAmount,
        public readonly int $fee,
        public readonly int $remainingBalance,
    ) {}
}
