<?php

namespace App\Models;

use App\Enums\FeeType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MerchantFeeSetting extends Model
{
    protected $fillable = [
        'merchant_id',
        'type',
        'value',
    ];

    protected function casts(): array
    {
        return [
            'type' => FeeType::class,
            'value' => 'decimal:2',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }
}
