<?php

namespace App\Models;

use App\Enums\ChargeType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletTransactionCharge extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'type',
        'amount',
        'fee_setting_id',
    ];

    protected $casts = [
        'type' => ChargeType::class,
        'amount' => 'integer',
        'created_at' => 'datetime:Y/m/d H:i:s',
    ];

    public function feeSetting(): BelongsTo
    {
        return $this->belongsTo(MerchantFeeSetting::class, 'fee_setting_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'wallet_transaction_id');
    }
}
