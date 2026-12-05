<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retires the pre-ledger inventory and bottling schema once everything reads
 * items, stock containers, the stock ledger and production batches:
 *
 *  - tables: ingredients, bottle_positions, herb_product (legacy recipes),
 *    herbs (legacy raw-material catalog, absorbed into items)
 *  - stock_containers: herb_id, size, trashed, deleted_at, steamed
 *  - batch_outputs.legacy_bottle_position_id, variants.stats
 *
 * Historical consumption documents that referenced a legacy position are
 * relinked to the production batch it became (not undone by down()).
 *
 * down() restores the schema. It refills what can be derived from the
 * canonical tables (catalog rows from items, container size/state/steaming
 * date, container material); historical bottle positions, ingredients and
 * legacy recipe rows are NOT restored — their content lives on in the ledger,
 * production batches and recipe versions. Restore a backup to get them back.
 */
return new class extends Migration
{
    /** What historical draws referenced before batches existed, and what they reference now. */
    private const LEGACY_POSITION_MORPH = 'App\\Models\\BottlePosition';

    private const BATCH_MORPH = 'App\\Domain\\Production\\Models\\ProductionBatch';

    public function up(): void
    {
        $this->relinkHistoricalDraws();

        $this->dropForeignKey('stock_containers', 'herb_id');

        Schema::table('stock_containers', function (Blueprint $table) {
            $table->dropColumn(['herb_id', 'size', 'trashed', 'deleted_at', 'steamed']);
        });

        $this->dropForeignKey('batch_outputs', 'legacy_bottle_position_id');
        $this->dropUniqueOn('batch_outputs', ['legacy_bottle_position_id']);

        Schema::table('batch_outputs', function (Blueprint $table) {
            $table->dropColumn('legacy_bottle_position_id');
        });

        Schema::table('variants', function (Blueprint $table) {
            $table->dropColumn('stats');
        });

        Schema::dropIfExists('ingredients');
        Schema::dropIfExists('bottle_positions');
        Schema::dropIfExists('herb_product');
        Schema::dropIfExists('herbs');
    }

    public function down(): void
    {
        Schema::create('herbs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('item_id')->unique();
            $table->string('name')->default('Unbenannt');
            $table->string('fullname')->default('Unbenanntes Kraut');
            $table->foreignId('supplier_id')->nullable();
            $table->json('stats')->nullable();
            $table->timestamps();

            $table->foreign('item_id')->references('id')->on('items')->restrictOnDelete()->cascadeOnUpdate();
        });

        Schema::create('herb_product', function (Blueprint $table) {
            $table->id();
            $table->foreignId('herb_id')->constrained('herbs')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete()->cascadeOnUpdate();
            $table->decimal('percentage');
            $table->timestamps();
        });

        Schema::create('bottle_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('variant_id')->constrained()->cascadeOnDelete()->cascadeOnUpdate();
            $table->integer('count');
            $table->string('charge')->nullable();
            $table->boolean('uploaded')->default(false);
            $table->timestamps();
        });

        Schema::create('ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_position_id')->constrained()->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('herb_id')->constrained('herbs')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('bag_id')->constrained('stock_containers')->restrictOnDelete()->cascadeOnUpdate();
            $table->decimal('amount', 10, 2);
            $table->timestamps();
        });

        Schema::table('variants', function (Blueprint $table) {
            $table->json('stats')->nullable();
        });

        Schema::table('batch_outputs', function (Blueprint $table) {
            $table->unsignedBigInteger('legacy_bottle_position_id')->nullable()->unique()->after('variant_id');
        });

        Schema::table('stock_containers', function (Blueprint $table) {
            $table->unsignedBigInteger('herb_id')->nullable()->after('lot_id');
            $table->integer('size')->default(0);
            $table->integer('trashed')->default(0);
            $table->date('steamed')->nullable();
            $table->softDeletes();
        });

        $this->restoreCatalogRows();
        $this->restoreContainerColumns();
    }

    /**
     * Historical consumption documents pointed at the legacy positions; point
     * them at the production batch each position became instead.
     */
    private function relinkHistoricalDraws(): void
    {
        DB::table('batch_outputs')
            ->whereNotNull('legacy_bottle_position_id')
            ->select('legacy_bottle_position_id', 'production_batch_id')
            ->orderBy('id')
            ->get()
            ->groupBy('production_batch_id')
            ->each(fn ($outputs, $batchId) => DB::table('stock_documents')
                ->where('reference_type', self::LEGACY_POSITION_MORPH)
                ->whereIn('reference_id', $outputs->pluck('legacy_bottle_position_id')->all())
                ->update(['reference_type' => self::BATCH_MORPH, 'reference_id' => $batchId]));
    }

    /**
     * One legacy catalog row per raw-material item, linked back from its containers.
     */
    private function restoreCatalogRows(): void
    {
        $fallbackSupplier = DB::table('suppliers')->min('id');

        DB::table('items')->where('type', 'raw_material')->orderBy('id')->lazyById()->each(function (object $item) use ($fallbackSupplier): void {
            $herbId = DB::table('herbs')->insertGetId([
                'item_id' => $item->id,
                'name' => $item->name,
                'fullname' => $item->full_name ?? $item->name,
                'supplier_id' => $item->default_supplier_id ?? $fallbackSupplier,
                'created_at' => $item->created_at,
                'updated_at' => $item->updated_at,
            ]);

            DB::table('stock_containers')->where('item_id', $item->id)->update(['herb_id' => $herbId]);
        });
    }

    /**
     * Size from the received quantity, discard state from the status (with
     * the remainder written off read back from the ledger), and the steaming
     * date from the metadata.
     */
    private function restoreContainerColumns(): void
    {
        $losses = DB::table('stock_ledger_entries')
            ->join('stock_documents', 'stock_documents.id', '=', 'stock_ledger_entries.stock_document_id')
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_ledger_entries.location_id')
            ->where('stock_locations.type', 'internal')
            ->where('stock_documents.type', 'loss')
            ->whereNotNull('stock_ledger_entries.container_id')
            ->groupBy('stock_ledger_entries.container_id')
            ->selectRaw('stock_ledger_entries.container_id as container_id, -SUM(stock_ledger_entries.quantity) as lost')
            ->pluck('lost', 'container_id');

        DB::table('stock_containers')->orderBy('id')->lazyById()->each(function (object $row) use ($losses): void {
            $metadata = json_decode((string) $row->metadata, true) ?: [];

            DB::table('stock_containers')->where('id', $row->id)->update([
                'size' => (int) round((float) $row->initial_quantity),
                'trashed' => max(0, (int) floor((float) $losses->get($row->id, 0))),
                'steamed' => $metadata['steamed'] ?? null,
                'deleted_at' => $row->status === 'open' ? null : $row->updated_at,
            ]);
        });
    }

    private function dropForeignKey(string $table, string $column): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $name = collect(Schema::getForeignKeys($table))->first(fn (array $key): bool => $key['columns'] === [$column])['name'] ?? null;

        if ($name === null && ! $sqlite) {
            return;
        }

        if ($sqlite && $name === null && ! collect(Schema::getForeignKeys($table))->contains(fn (array $key): bool => $key['columns'] === [$column])) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($sqlite, $column, $name) {
            $blueprint->dropForeign($sqlite ? [$column] : $name);
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function dropUniqueOn(string $table, array $columns): void
    {
        $name = collect(Schema::getIndexes($table))
            ->first(fn (array $index): bool => $index['unique'] && ! $index['primary'] && $index['columns'] === $columns)['name'] ?? null;

        if ($name !== null) {
            Schema::table($table, function (Blueprint $blueprint) use ($name) {
                $blueprint->dropUnique($name);
            });
        }
    }
};
