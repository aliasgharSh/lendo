<?php

namespace App\Models;

use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Merchant extends Authenticatable
{
    use HasApiTokens, HasFactory;

    protected $fillable = [
        'name',
        'username',
        'password',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function feeSettings(): HasMany
    {
        return $this->hasMany(MerchantFeeSetting::class);
    }

    public function activeFeeSettings(): HasMany
    {
        return $this->hasMany(MerchantFeeSetting::class)
            ->where('is_active', true);
    }

    public function activeFeeSettingFor(TransactionType $operation): ?MerchantFeeSetting
    {
        return $this->feeSettings()
            ->where('operation', $operation)
            ->where('is_active', true)
            ->first();
    }
}
