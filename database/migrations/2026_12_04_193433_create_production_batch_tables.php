<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Production batches: one mix of one product inside a production run
 * (bottles), its outputs per finished good, and the containers it draws from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('product_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('recipe_version_id')->nullable()->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->string('status', 24)->default('draft')->index();
            $table->string('printed_lot_number', 64)->nullable()->index();
            $table->boolean('is_generated_lot_number')->default(false);
            $table->string('generated_lot_number', 64)->nullable()->unique();
            $table->foreignId('provenance_lot_id')->nullable()->constrained('lots')->restrictOnDelete()->cascadeOnUpdate();
            $table->boolean('printed_number_unverified')->default(false);
            $table->text('printed_number_discrepancy')->nullable();
            $table->foreignId('consumption_document_id')->nullable()->unique()
                ->constrained('stock_documents')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('reversal_document_id')->nullable()->unique()
                ->constrained('stock_documents')->restrictOnDelete()->cascadeOnUpdate();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete()->cascadeOnUpdate();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['bottle_id', 'status']);
            $table->index(['product_id', 'status']);
        });

        Schema::create('batch_outputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_batch_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('item_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('variant_id')->nullable()->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('legacy_bottle_position_id')->nullable()->unique()
                ->constrained('bottle_positions')->nullOnDelete()->cascadeOnUpdate();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_fill_weight', 12, 3);
            $table->boolean('uploaded_to_external')->default(false);
            $table->timestamps();

            $table->index(['production_batch_id', 'item_id']);
        });

        Schema::create('batch_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_batch_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->string('allocation_key', 128)->unique();
            $table->foreignId('item_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('lot_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('bag_id')->nullable()->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->decimal('planned_quantity', 12, 3);
            $table->decimal('actual_quantity', 12, 3);
            $table->timestamps();

            $table->index(['production_batch_id', 'item_id']);
            $table->index('lot_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('batch_allocations');
        Schema::dropIfExists('batch_outputs');
        Schema::dropIfExists('production_batches');
    }
};
