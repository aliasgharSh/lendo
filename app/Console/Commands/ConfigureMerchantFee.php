<?php

namespace App\Console\Commands;

use App\Models\Merchant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ConfigureMerchantFee extends Command
{
    protected $signature = 'app:configure-merchant-fee';

    protected $description = 'Configure fee settings for a merchant';

    public function handle(): int
    {
        $username = $this->ask('Enter merchant username');

        $merchant = Merchant::where('username', $username)->first();

        if (! $merchant) {
            $this->error('Merchant not found.');

            return self::FAILURE;
        }

        $type = $this->choice(
            'Select fee type:',
            ['free', 'fixed', 'percentage'],
            'free'
        );

        $value = 0;

        if ($type !== 'free') {
            $value = $this->ask('Enter fee value');

            $validator = Validator::make(
                ['value' => $value],
                [
                    'value' => [
                        'required',
                        'numeric',
                        'min:0.01',
                    ],
                ]
            );

            if ($validator->fails()) {
                $this->error($validator->errors()->first('value'));

                return self::FAILURE;
            }

            if ($type === 'percentage' && $value > 100) {
                $this->error('Percentage fee cannot be greater than 100.');

                return self::FAILURE;
            }
        }

        try {
            DB::transaction(function () use ($merchant, $type, $value) {

                // Lock merchant to prevent concurrent fee changes.
                $merchant = Merchant::whereKey($merchant->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Deactivate previous active setting.
                $merchant->feeSettings()
                    ->where('is_active', true)
                    ->update(['is_active' => false]);

                // Create new fee setting.
                $merchant->feeSettings()->create([
                    'type' => $type,
                    'value' => $value,
                    'is_active' => true,
                ]);
            });
        } catch (\Throwable $e) {
            $this->error('Failed to configure merchant fee.');

            report($e);

            return self::FAILURE;
        }

        $this->info('Merchant fee setting saved successfully.');

        return self::SUCCESS;
    }
}
