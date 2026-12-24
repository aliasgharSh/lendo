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
            $table->foreignId('merchant_id')->constrained('merchants');
            $table->enum('operation',['deposit','withdrawal','transfer']);
            $table->enum('type', ['fixed', 'percentage']);
            $table->decimal('value', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedTinyInteger('active_flag')->nullable()->storedAs('CASE WHEN is_active THEN 1 END');
            $table->timestamp("created_at");
            $table->unique(['merchant_id', 'operation', 'active_flag']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('merchant_fee_setiings');
    }
};
