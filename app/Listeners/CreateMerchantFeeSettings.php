<?php

namespace App\Listeners;

use App\Enums\FeeType;
use App\Events\MerchantCreated;

class CreateMerchantFeeSettings
{

    public function handle(MerchantCreated $event): void
    {
        $event->merchant->feeSetting()->create([
            'type' => FeeType::FREE->value,
            'value' => 0,
        ]);
    }
}
