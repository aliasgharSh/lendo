<?php

namespace App\Console\Commands;

use App\Events\MerchantCreated;
use App\Models\Merchant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateMerchant extends Command
{

    protected $signature = 'app:create-merchant';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $data = [
            'name' => $this->ask('Enter merchant name'),
            'username' => $this->ask('Enter merchant username'),
            'password' => $this->secret('Enter merchant password'),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'min:3', 'max:50'],
            'username' => ['required', 'string', 'unique:merchants,username', 'min:3', 'max:50'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
        ]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        DB::transaction(function () use ($validator) {
            $merchant = Merchant::create($validator->validated());
            event(new MerchantCreated($merchant));
        });

        $this->info('Merchant created successfully.');

        return self::SUCCESS;
    }
}
