<?php

namespace App\Enums;

use App\Strategies\Fee\FeeStrategyInterface;
use App\Strategies\Fee\FixedFeeStrategy;
use App\Strategies\Fee\PercentageFeeStrategy;

enum FeeType: string
{
    case FIXED = 'fixed';
    case PERCENTAGE = 'percentage';
}
