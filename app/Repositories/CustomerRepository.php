<?php

namespace App\Repositories;

use App\Models\Customer;
use App\Models\Merchant;

class CustomerRepository
{
    public function findByMerchantAndUuid(Merchant $merchant, string $uuid): Customer
    {
        return $merchant->customers()->where('uuid', $uuid)->firstOrFail();
    }
    public function firstOrCreateByMerchantAndUuid(Merchant $merchant,string $uuid): Customer
    {
        return $merchant->customers()->firstOrCreate([
            'uuid' => $uuid,
        ]);
    }
}
