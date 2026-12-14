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
        Schema::create('merchant_fee_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId("merchant_id")->unique()->constrained("merchants");
            $table->enum("type",["free","fixed","percentage"])->default("free");
            $table->decimal('value', 15, 2)->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('merchant_fee_settings');
    }
};
