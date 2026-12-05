<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usage/sales projections per catalog item, rebuilt nightly. Holds history
 * and rates only: live stock is always read from stock_balances (materials)
 * or variants.stock (finished goods), never from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_forecasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->unique()->constrained()->cascadeOnDelete()->cascadeOnUpdate();
            $table->date('window_start');
            $table->date('window_end');
            $table->timestamp('generated_at');
            $table->json('usage_series');
            $table->json('stock_series');
            $table->decimal('total_usage', 14, 3)->default(0);
            $table->decimal('avg_daily_usage', 14, 4)->default(0);
            $table->decimal('avg_weekly_usage', 14, 4)->default(0);
            $table->decimal('avg_monthly_usage', 14, 4)->default(0);
            $table->decimal('forecast_daily_usage', 14, 4)->default(0);
            $table->date('depletion_date')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_forecasts');
    }
};
