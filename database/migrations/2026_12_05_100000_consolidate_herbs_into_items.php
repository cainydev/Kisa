<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes items the catalog master: every item carries its own name, full name
 * and default supplier. Raw materials take them from their legacy catalog
 * row; finished goods are named "<product> <size> g". The legacy rows
 * themselves are dropped by the retirement migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->string('name')->nullable()->after('id');
            $table->string('full_name')->nullable()->after('name');
            $table->unsignedBigInteger('default_supplier_id')->nullable()->after('full_name');
        });

        $this->backfillRawMaterials();
        $this->backfillFinishedGoods();

        DB::table('items')->whereNull('name')->orderBy('id')->lazyById()
            ->each(fn (object $item) => DB::table('items')->where('id', $item->id)->update(['name' => "Item #{$item->id}"]));

        // One operation per call: SQLite rebuilds the table for change() and
        // foreign keys, and must not lose an index added in the same call.
        Schema::table('items', function (Blueprint $table) {
            $table->string('name')->nullable(false)->change();
        });

        Schema::table('items', function (Blueprint $table) {
            $table->index('name');
        });

        Schema::table('items', function (Blueprint $table) {
            $table->foreign('default_supplier_id')->references('id')->on('suppliers')
                ->nullOnDelete()->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropForeign(['default_supplier_id']);
        });

        Schema::table('items', function (Blueprint $table) {
            $table->dropIndex(['name']);
        });

        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn(['name', 'full_name', 'default_supplier_id']);
        });
    }

    private function backfillRawMaterials(): void
    {
        if (! Schema::hasTable('herbs')) {
            return;
        }

        $suppliers = DB::table('suppliers')->pluck('id')->flip();

        DB::table('herbs')->orderBy('id')->lazyById()->each(function (object $row) use ($suppliers): void {
            DB::table('items')->where('id', $row->item_id)->update([
                'name' => $row->name,
                'full_name' => $row->fullname,
                'default_supplier_id' => $suppliers->has($row->supplier_id) ? $row->supplier_id : null,
            ]);
        });
    }

    private function backfillFinishedGoods(): void
    {
        DB::table('variants')
            ->join('products', 'products.id', '=', 'variants.product_id')
            ->select('variants.id', 'variants.item_id', 'variants.size', 'products.name')
            ->orderBy('variants.id')
            ->lazyById(500, 'variants.id', 'id')
            ->each(fn (object $row) => DB::table('items')->where('id', $row->item_id)->update([
                'name' => trim("{$row->name} {$row->size} g"),
            ]));
    }
};
