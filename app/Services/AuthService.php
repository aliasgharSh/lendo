<?php

namespace App\Services;

use App\Models\Merchant;
use Illuminate\Support\Facades\Hash;

class AuthService
{
    /**
     * Create a new class instance.
     */
    public function create(array $data): Merchant
    {
        return Merchant::create([
            "name" => $data["name"],
            "username" => $data["username"],
            "password" => $data["password"],
        ]);
    }


    public function login(array $data): Merchant|false
    {
        $merchant = Merchant::where('username', $data['username'])->first();

        if (!$merchant ||!$merchant->is_active ||!Hash::check($data['password'], $merchant->password))
        {
            return false;
        }

        return $merchant;
    }
}
