<?php

namespace App\Models;

use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WalletTransaction extends Model
{
    use HasFactory;

    const UPDATED_AT = null;

    protected $fillable = [
        'type',
        'amount',
        'before_balance',
        'after_balance',
        'idempotency_key',
    ];

    protected $casts = [
        'type' => TransactionType::class,
        'amount' => 'integer',
        'before_balance' => 'integer',
        'after_balance' => 'integer',
        'created_at' => 'datetime:Y/m/d H:i:s',
    ];

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function charge(): HasOne
    {
        return $this->hasOne(WalletTransactionCharge::class);
    }
}
