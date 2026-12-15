<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MerchantCreated
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $merchant;
    public function __construct($merchant)
    {
        $this->merchant=$merchant;
    }

}
