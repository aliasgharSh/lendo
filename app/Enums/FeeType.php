<?php

namespace App\Enums;

enum FeeType: string
{
    case FREE = 'free';
    case FIXED = 'fixed';
    case PERCENTAGE = 'percentage';
}
