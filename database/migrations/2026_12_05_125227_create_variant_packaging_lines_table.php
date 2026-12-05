<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The piece-based packaging bill of materials of a variant: which packaging
 * items (pouches, labels, ...) and how many of each one produced unit uses.
 * Posting a batch consumes them in the same document as its raw materials.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('variant_packaging_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('variant_id')->constrained()->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('item_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->decimal('quantity_per_unit', 10, 3)->default(1);
            $table->timestamps();

            $table->unique(['variant_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variant_packaging_lines');
    }
};
