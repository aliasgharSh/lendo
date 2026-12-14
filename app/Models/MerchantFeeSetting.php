<?php

namespace App\Models;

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
            'value' => 'decimal:2',
        ];
    }
    
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }
}
