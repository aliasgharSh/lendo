<?php

namespace App\Models;

use App\Enums\FeeType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MerchantFeeSetting extends Model
{
    protected $fillable = [
        'type',
        'value',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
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
