<?php

namespace App\Repositories;

use App\Enums\ChargeType;
use App\Models\WalletTransaction;
use App\Models\WalletTransactionCharge;

class WalletTransactionChargeRepository
{
    public function create(WalletTransaction $transaction,int $amount,int $feeSettingId): WalletTransactionCharge {
        return $transaction->charge()->create([
            'amount'         => $amount,
            'fee_setting_id' => $feeSettingId,
        ]);
    }
}
