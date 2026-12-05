<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Wallet\WalletController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');


Route::prefix('auth')->controller(AuthController::class)->group(function () {
    //Route::post('/register', 'register');
    Route::post('/login', 'login')->middleware('Throttle:1440,1');
    // Route::middleware('auth:sanctum')->group(function () {
    //     Route::post('/logout', 'logout');
    // });
});

Route::middleware(["auth:sanctum","ensure.customer"])->prefix("wallet")->controller(WalletController::class)->group(function () {
    Route::get("/show/{uuid}","show")->name("show");
    Route::post("/deposit/{uuid}","deposit")->name("deposit")->middleware(['EnsureIdempotency','Throttle:1,1']);
    Route::post("/withdraw/{uuid}","withdraw")->name("withdraw")->middleware(['EnsureIdempotency','Throttle:1,1']);
    Route::get("/transactions/{uuid}","transactions")->name("transactions");
});
