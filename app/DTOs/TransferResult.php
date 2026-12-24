<?php

namespace App\DTOs;

use App\Models\Wallet;

readonly class TransferResult
{
    public function __construct(
        public Wallet $senderWallet,
        public Wallet $recipientWallet,
        public int $requestedAmount,
        public int $fee,
        public int $senderRemainingBalance,
        public int $recipientRemainingBalance,
    ) {}
}
