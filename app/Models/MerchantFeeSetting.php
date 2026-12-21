<?php

namespace App\Models;

use App\Enums\FeeType;
use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MerchantFeeSetting extends Model
{
    const UPDATED_AT = null;
    
    protected $fillable = [
        'merchant_id',
        'operation',
        'type',
        'value',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'operation' => TransactionType::class,
            'type' => FeeType::class,
            'value' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function walletTransactionCharges(): HasMany
    {
        return $this->hasMany(WalletTransactionCharge::class, 'fee_setting_id');
    }
}
