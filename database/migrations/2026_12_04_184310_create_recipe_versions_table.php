<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versioned recipes. Each product's current herb_product rows become its
 * version 1. The legacy pivot stays in place and is dual-written until every
 * reader has moved over.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipe_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedInteger('version');
            $table->timestamp('valid_from');
            $table->timestamp('superseded_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete()->cascadeOnUpdate();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'version']);
            $table->index(['product_id', 'superseded_at']);
        });

        Schema::create('recipe_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_version_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('item_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->decimal('percentage', 6, 3);
            $table->timestamps();

            $table->unique(['recipe_version_id', 'item_id']);
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_lines');
        Schema::dropIfExists('recipe_versions');
    }

    /**
     * One version 1 per product that has herb_product rows. A herb listed twice
     * in a legacy recipe becomes one line carrying the summed share, so the
     * recipe keeps its total.
     */
    private function backfill(): void
    {
        $recipes = DB::table('herb_product')
            ->join('herbs', 'herbs.id', '=', 'herb_product.herb_id')
            ->select('herb_product.product_id', 'herb_product.percentage', 'herb_product.created_at', 'herbs.item_id')
            ->orderBy('herb_product.id')
            ->get()
            ->groupBy('product_id');

        $productCreatedAt = DB::table('products')
            ->whereIn('id', $recipes->keys())
            ->pluck('created_at', 'id');

        foreach ($recipes as $productId => $rows) {
            $now = now();
            $validFrom = $rows->pluck('created_at')->filter()->min()
                ?? $productCreatedAt->get($productId)
                ?? $now;

            $versionId = DB::table('recipe_versions')->insertGetId([
                'product_id' => $productId,
                'version' => 1,
                'valid_from' => $validFrom,
                'superseded_at' => null,
                'created_by' => null,
                'note' => 'Initial backfill from herb_product',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('recipe_lines')->insert(
                $rows->groupBy('item_id')
                    ->map(fn ($lines, $itemId): array => [
                        'recipe_version_id' => $versionId,
                        'item_id' => $itemId,
                        'percentage' => round($lines->sum(fn ($line): float => (float) $line->percentage), 3),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])
                    ->values()
                    ->all()
            );
        }
    }
};
