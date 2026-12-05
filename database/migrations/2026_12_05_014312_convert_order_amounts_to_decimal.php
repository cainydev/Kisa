<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money as exact decimals instead of binary floats.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('total', 12, 2)->change();
        });

        Schema::table('order_positions', function (Blueprint $table) {
            $table->decimal('price', 12, 2)->change();
            $table->decimal('tax_percent', 5, 2)->change();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->float('total')->change();
        });

        Schema::table('order_positions', function (Blueprint $table) {
            $table->float('price')->change();
            $table->float('tax_percent')->change();
        });
    }
};
