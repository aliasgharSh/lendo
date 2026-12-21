<?php

namespace App\Console\Commands;

use App\Enums\FeeType;
use App\Enums\TransactionType;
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

        $operation = TransactionType::from(
            $this->choice(
                'Select operation:',
                [TransactionType::WITHDRAWAL->value],
                TransactionType::WITHDRAWAL->value
            )
        );

        $type = $this->choice(
            'Select fee type:',
            [
                FeeType::FIXED->value,
                FeeType::PERCENTAGE->value,
            ]
        );

        $value = $this->ask('Enter fee value');

        $rules = ['required', 'numeric', 'min:0.01'];

        if ($type === FeeType::FIXED->value) {
            $rules[] = 'integer';
        }

        if ($type === FeeType::PERCENTAGE->value) {
            $rules[] = 'max:100';
        }

        $validator = Validator::make(
            ['value' => $value],
            ['value' => $rules]
        );

        if ($validator->fails()) {
            $this->error($validator->errors()->first('value'));

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($merchant, $operation, $type, $value) {
                $merchant = Merchant::whereKey($merchant->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $merchant->feeSettings()
                    ->where('operation', $operation->value)
                    ->where('is_active', true)
                    ->update(['is_active' => false]);

                $merchant->feeSettings()->create([
                    'operation' => $operation->value,
                    'type' => $type,
                    'value' => $value,
                    'is_active' => true,
                ]);
            });
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            $this->line($e->getFile() . ':' . $e->getLine());

            report($e);

            return self::FAILURE;
        }

        $this->info('Merchant fee setting saved successfully.');

        return self::SUCCESS;
    }
}
