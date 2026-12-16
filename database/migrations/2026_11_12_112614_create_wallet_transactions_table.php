<?php

use App\Models\Merchant;
use App\Models\Wallet;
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
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId("wallet_id")->constrained("wallets");
            $table->enum("type", ["deposit", "withdrawal"]);
            $table->unsignedBigInteger("amount");
            $table->unsignedBigInteger("fee")->default(0);
            $table->unsignedBigInteger("before_balance");
            $table->unsignedBigInteger("after_balance");
            $table->uuid("idempotency_key");
            $table->foreignId("fee_setting_id")->nullable()->constrained("merchant_fee_settings");
            $table->unique(['wallet_id', 'idempotency_key']);
            $table->timestamp("created_at");
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wallet_transactions');
    }
};
