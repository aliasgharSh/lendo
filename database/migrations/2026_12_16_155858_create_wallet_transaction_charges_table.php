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
            $table->foreignId('wallet_transaction_id')->constrained('wallet_transactions');
            $table->string('type', 20)->default('fee');
            $table->foreignId('fee_setting_id')->nullable()->constrained('merchant_fee_settings');
            $table->unsignedBigInteger('amount');
            $table->timestamp('created_at')->useCurrent();;
            $table->unique(['wallet_transaction_id', 'type']);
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
