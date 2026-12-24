<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Wallet\WalletController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');


Route::prefix('auth')->controller(AuthController::class)->group(function () {
    Route::post('/login', 'login');
    // Route::middleware('auth:sanctum')->group(function () {
    //     Route::post('/logout', 'logout');
    // });
});

Route::middleware(["auth:sanctum", "ensure.customer"])->prefix("wallet")->controller(WalletController::class)->group(function () {
    Route::get("/{uuid}", "show")->name("show");
    Route::post("/{uuid}/deposits", "deposit")->name("deposit")->middleware('EnsureIdempotency');
    Route::post("/{uuid}/withdrawals", "withdraw")->name("withdraw")->middleware('EnsureIdempotency');
    Route::post("/{uuid}/transfer", "transfer")->name("transfer")->middleware('EnsureIdempotency');
    Route::get("/{uuid}/transactions", "transactions")->name("transactions");
});
