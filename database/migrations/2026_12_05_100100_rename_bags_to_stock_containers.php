<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Containers become a first-class stock entity: the legacy table is renamed
 * to stock_containers and gains the item it holds, its received quantity, a
 * status and free-form metadata (the steaming date moves there). The
 * ledger, balance and allocation tables refer to it as container_id.
 *
 * The legacy quantity columns stay until the retirement migration, so the
 * historical backfills that run in between can still read them.
 */
return new class extends Migration
{
    /** Tables whose bag_id becomes container_id, and the composite index each keeps with location_id. */
    private const REFERENCING = [
        'stock_ledger_entries' => true,
        'stock_balances' => true,
        'batch_allocations' => false,
    ];

    private const LEGACY_MORPH = 'App\\Models\\Bag';

    private const CONTAINER_MORPH = 'App\\Domain\\Stock\\Models\\StockContainer';

    public function up(): void
    {
        Schema::table('bags', function (Blueprint $table) {
            $table->unsignedBigInteger('item_id')->nullable()->after('id');
            $table->decimal('initial_quantity', 12, 3)->nullable()->after('specification');
            $table->string('status', 16)->default('open')->after('initial_quantity');
            $table->json('metadata')->nullable()->after('status');
        });

        $this->backfill();

        // One operation per call: SQLite rebuilds the table for change() and
        // foreign keys, and must not lose an index added in the same call.
        Schema::table('bags', function (Blueprint $table) {
            $table->unsignedBigInteger('item_id')->nullable(false)->change();
            $table->decimal('initial_quantity', 12, 3)->nullable(false)->change();
        });

        Schema::table('bags', function (Blueprint $table) {
            $table->index('status');
        });

        Schema::table('bags', function (Blueprint $table) {
            $table->index(['item_id', 'status']);
        });

        Schema::table('bags', function (Blueprint $table) {
            $table->foreign('item_id')->references('id')->on('items')->restrictOnDelete()->cascadeOnUpdate();
        });

        Schema::rename('bags', 'stock_containers');

        foreach (self::REFERENCING as $table => $withLocationIndex) {
            $this->renameReference($table, 'bag_id', 'container_id', 'stock_containers', $withLocationIndex);
        }

        DB::table('stock_documents')->where('reference_type', self::LEGACY_MORPH)->update(['reference_type' => self::CONTAINER_MORPH]);
    }

    public function down(): void
    {
        DB::table('stock_documents')->where('reference_type', self::CONTAINER_MORPH)->update(['reference_type' => self::LEGACY_MORPH]);

        foreach (array_reverse(self::REFERENCING, true) as $table => $withLocationIndex) {
            $this->renameReference($table, 'container_id', 'bag_id', 'bags', $withLocationIndex, renamedTableFirst: false);
        }

        Schema::rename('stock_containers', 'bags');

        foreach (self::REFERENCING as $table => $withLocationIndex) {
            $this->repointForeignKey($table, 'bag_id', 'bags');
        }

        $this->dropForeignKey('bags', 'item_id');

        Schema::table('bags', function (Blueprint $table) {
            $table->dropIndex(['item_id', 'status']);
        });

        Schema::table('bags', function (Blueprint $table) {
            $table->dropIndex(['status']);
        });

        Schema::table('bags', function (Blueprint $table) {
            $table->dropColumn(['item_id', 'initial_quantity', 'status', 'metadata']);
        });
    }

    /**
     * item_id from the lot, initial_quantity from the legacy size, status from
     * the legacy discard state (closed with a remainder written off, empty
     * without one), and the steaming date into metadata.
     */
    private function backfill(): void
    {
        DB::table('bags')
            ->join('lots', 'lots.id', '=', 'bags.lot_id')
            ->select('bags.id', 'bags.size', 'bags.trashed', 'bags.deleted_at', 'bags.steamed', 'lots.item_id')
            ->orderBy('bags.id')
            ->lazyById(500, 'bags.id', 'id')
            ->each(fn (object $row) => DB::table('bags')->where('id', $row->id)->update([
                'item_id' => $row->item_id,
                'initial_quantity' => number_format((float) $row->size, 3, '.', ''),
                'status' => match (true) {
                    $row->deleted_at === null => 'open',
                    (int) $row->trashed > 0 => 'closed',
                    default => 'empty',
                },
                'metadata' => $row->steamed !== null
                    ? json_encode(['steamed' => substr((string) $row->steamed, 0, 10)])
                    : null,
            ]));
    }

    /**
     * Rename a container reference column. MariaDB drops and recreates the
     * foreign key and indexes under their new names; SQLite renames the column
     * in place (it rewrites the key itself) and recreates the index.
     */
    private function renameReference(string $table, string $from, string $to, string $references, bool $withLocationIndex, bool $renamedTableFirst = true): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';

        if (! $sqlite) {
            $this->dropForeignKey($table, $from);
        }

        if ($withLocationIndex) {
            $this->dropIndexOn($table, [$from, 'location_id']);
        }

        Schema::table($table, function (Blueprint $blueprint) use ($from, $to) {
            $blueprint->renameColumn($from, $to);
        });

        if ($withLocationIndex) {
            Schema::table($table, function (Blueprint $blueprint) use ($to) {
                $blueprint->index([$to, 'location_id']);
            });
        }

        if (! $sqlite && $renamedTableFirst) {
            Schema::table($table, function (Blueprint $blueprint) use ($to, $references) {
                $blueprint->foreign($to)->references('id')->on($references)->restrictOnDelete()->cascadeOnUpdate();
            });
        }
    }

    /**
     * On the way down the column is renamed before the table, so MariaDB
     * re-adds the foreign key once the table is back under its old name.
     */
    private function repointForeignKey(string $table, string $column, string $references): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $references) {
            $blueprint->foreign($column)->references('id')->on($references)->restrictOnDelete()->cascadeOnUpdate();
        });
    }

    private function dropForeignKey(string $table, string $column): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $name = collect(Schema::getForeignKeys($table))->first(fn (array $key): bool => $key['columns'] === [$column])['name'] ?? null;

        if ($name === null && ! $sqlite) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($sqlite, $column, $name) {
            $blueprint->dropForeign($sqlite ? [$column] : $name);
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function dropIndexOn(string $table, array $columns): void
    {
        $name = collect(Schema::getIndexes($table))
            ->first(fn (array $index): bool => ! $index['primary'] && ! $index['unique'] && $index['columns'] === $columns)['name'] ?? null;

        if ($name !== null) {
            Schema::table($table, function (Blueprint $blueprint) use ($name) {
                $blueprint->dropIndex($name);
            });
        }
    }
};
