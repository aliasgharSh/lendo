<?php

namespace Tests\Unit\Services;

use App\Enums\FeeType;
use App\Models\MerchantFeeSetting;
use App\Services\FeeCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeeCalculatorTest extends TestCase
{
    public function test_returns_amount_when_there_is_no_fee_setting(): void
    {
        $this->assertSame(1000, (new FeeCalculator())->calculator(null, 1000));
    }

    public function test_ignores_inactive_fee_setting(): void
    {
        $setting = $this->setting(FeeType::FIXED, 50, false);

        $this->assertSame(1000, (new FeeCalculator())->calculator($setting, 1000));
    }

    #[DataProvider('feeCases')]
    public function test_calculates_total(FeeType $type, float $value, int $amount, int $expected): void
    {
        $setting = $this->setting($type, $value);

        $this->assertSame($expected, (new FeeCalculator())->calculator($setting, $amount));
    }

    public static function feeCases(): array
    {
        return [
            'free'                  => [FeeType::FREE, 50, 1000, 1000],
            'fixed'                 => [FeeType::FIXED, 50, 1000, 1050],
            'fixed drops decimals'  => [FeeType::FIXED, 50.9, 1000, 1050],
            'percentage'            => [FeeType::PERCENTAGE, 2, 1000, 1020],
            'percentage rounds up'  => [FeeType::PERCENTAGE, 1.5, 100, 102],
            'percentage rounds down' => [FeeType::PERCENTAGE, 1.4, 100, 101],
            'fee rounds to zero'    => [FeeType::PERCENTAGE, 1, 10, 10],
        ];
    }

    private function setting(FeeType $type, float $value, bool $active = true): MerchantFeeSetting
    {
        return (new MerchantFeeSetting())->forceFill([
            'type'      => $type,
            'value'     => $value,
            'is_active' => $active,
        ]);
    }
}
