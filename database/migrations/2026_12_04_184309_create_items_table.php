<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gives every raw material (herbs) and finished good (variants) a permanent
 * catalog Item. The backfill runs in
 * PHP through the query builder so it behaves identically on MariaDB and
 * SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32)->index();
            $table->string('base_unit', 16);
            $table->string('stock_source', 16);
            $table->boolean('is_lot_tracked')->default(false);
            $table->boolean('is_container_tracked')->default(false);
            $table->timestamps();
        });

        Schema::table('herbs', function (Blueprint $table) {
            $table->unsignedBigInteger('item_id')->nullable()->after('id');
        });

        Schema::table('variants', function (Blueprint $table) {
            $table->unsignedBigInteger('item_id')->nullable()->after('id');
            $table->timestamp('stock_synced_at')->nullable()->after('stock');
        });

        $this->backfill('herbs', [
            'type' => 'raw_material',
            'base_unit' => 'gram',
            'stock_source' => 'ledger',
            'is_lot_tracked' => true,
            'is_container_tracked' => true,
        ]);

        $this->backfill('variants', [
            'type' => 'finished_good',
            'base_unit' => 'piece',
            'stock_source' => 'external',
            'is_lot_tracked' => false,
            'is_container_tracked' => false,
        ]);

        // One operation per call: SQLite rebuilds the table for change() and
        // foreign keys, and must not lose an index added in the same call.
        foreach (['herbs', 'variants'] as $owner) {
            Schema::table($owner, function (Blueprint $table) {
                $table->unsignedBigInteger('item_id')->nullable(false)->change();
            });

            Schema::table($owner, function (Blueprint $table) {
                $table->unique('item_id');
            });

            Schema::table($owner, function (Blueprint $table) {
                $table->foreign('item_id')->references('id')->on('items')
                    ->restrictOnDelete()->cascadeOnUpdate();
            });
        }
    }

    public function down(): void
    {
        foreach (['herbs', 'variants'] as $owner) {
            Schema::table($owner, function (Blueprint $table) {
                $table->dropForeign(['item_id']);
            });

            Schema::table($owner, function (Blueprint $table) {
                $table->dropUnique(['item_id']);
            });
        }

        Schema::table('variants', function (Blueprint $table) {
            $table->dropColumn(['item_id', 'stock_synced_at']);
        });

        Schema::table('herbs', function (Blueprint $table) {
            $table->dropColumn('item_id');
        });

        Schema::dropIfExists('items');
    }

    /**
     * Create one item per row of the owner table and link it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function backfill(string $owner, array $attributes): void
    {
        DB::table($owner)->whereNull('item_id')->orderBy('id')->lazyById()->each(
            function (object $row) use ($owner, $attributes): void {
                $now = now();
                $itemId = DB::table('items')->insertGetId([
                    ...$attributes,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table($owner)->where('id', $row->id)->update(['item_id' => $itemId]);
            }
        );
    }
};
