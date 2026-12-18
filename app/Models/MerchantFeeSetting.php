<?php

namespace App\Models;

use App\Enums\FeeType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MerchantFeeSetting extends Model
{
    use HasFactory;
    protected $fillable = [
        'merchant_id',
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
}
