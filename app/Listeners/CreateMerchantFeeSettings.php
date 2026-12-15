<?php

namespace App\Listeners;

use App\Enums\FeeType;
use App\Events\MerchantCreated;

use Illuminate\Support\Facades\DB;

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
