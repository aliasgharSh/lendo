<?php

namespace App\Repositories;

use App\Enums\ChargeType;
use App\Models\WalletTransaction;
use App\Models\WalletTransactionCharge;

class WalletTransactionChargeRepository
{
    public function create(
        WalletTransaction $transaction,
        ChargeType $type,
        int $amount,
        ?int $feeSettingId = null
    ): WalletTransactionCharge {
        return $transaction->charges()->create([
            'type'           => $type,
            'amount'         => $amount,
            'fee_setting_id' => $feeSettingId,
        ]);
    }
}
