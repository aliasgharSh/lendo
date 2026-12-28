<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('wallet_transaction_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_transaction_id')->unique()->constrained('wallet_transactions');
            $table->foreignId('fee_setting_id')->constrained('merchant_fee_settings');
            $table->unsignedBigInteger('amount');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wallet_transaction_charges');
    }
};
