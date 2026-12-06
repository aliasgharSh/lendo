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

Route::middleware(["auth:sanctum","ensure.customer"])->prefix("wallet")->controller(WalletController::class)->group(function () {
    Route::get("/show/{uuid}","show")->name("show");
    // چون از این به بعد کاستومر خودش درخواست نمیده باید تراتل برداشته بشه یا تغییر کنه.
    Route::post("/deposit/{uuid}","deposit")->name("deposit")->middleware('EnsureIdempotency');
    Route::post("/withdraw/{uuid}","withdraw")->name("withdraw")->middleware('EnsureIdempotency');
    Route::get("/transactions/{uuid}","transactions")->name("transactions");
});
