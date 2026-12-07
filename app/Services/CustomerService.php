<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Merchant;

class CustomerService
{
    /**
     * Create a new class instance.
     */
    public function findOrCreate(Merchant $merchant,string $uuid): Customer
    {
        return $merchant->customers()->firstOrCreate([
            'uuid' => $uuid,
        ]);
    }
}
