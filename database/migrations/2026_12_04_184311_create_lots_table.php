<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier lots. Every bag, discarded ones included, is grouped into the lot
 * identified by (herb item, supplier, trimmed charge). The best-before date
 * stays on the bag: sacks of one lot from different deliveries carry their
 * own MHD.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->string('supplier_lot_number', 255);
            $table->string('status', 32)->default('unrestricted');
            $table->boolean('is_organic')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['item_id', 'supplier_id', 'supplier_lot_number']);
            $table->index(['item_id', 'status']);
        });

        Schema::table('bags', function (Blueprint $table) {
            $table->unsignedBigInteger('lot_id')->nullable()->after('herb_id');
        });

        $this->backfill();

        // One operation per call: SQLite rebuilds the table for change() and
        // foreign keys, and must not lose an index added in the same call.
        Schema::table('bags', function (Blueprint $table) {
            $table->unsignedBigInteger('lot_id')->nullable(false)->change();
        });

        Schema::table('bags', function (Blueprint $table) {
            $table->index('lot_id');
        });

        Schema::table('bags', function (Blueprint $table) {
            $table->foreign('lot_id')->references('id')->on('lots')
                ->restrictOnDelete()->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::table('bags', function (Blueprint $table) {
            $table->dropForeign(['lot_id']);
        });

        Schema::table('bags', function (Blueprint $table) {
            $table->dropIndex(['lot_id']);
        });

        Schema::table('bags', function (Blueprint $table) {
            $table->dropColumn('lot_id');
        });

        Schema::dropIfExists('lots');
    }

    private function backfill(): void
    {
        $suppliers = DB::table('suppliers')->pluck('id')->flip();
        $usedBags = DB::table('ingredients')->distinct()->pluck('bag_id')->flip();

        // Query builder, not Eloquent: soft-deleted bags must get a lot too.
        $bags = DB::table('bags')
            ->join('herbs', 'herbs.id', '=', 'bags.herb_id')
            ->leftJoin('deliveries', 'deliveries.id', '=', 'bags.delivery_id')
            ->select([
                'bags.id', 'bags.charge', 'bags.bio', 'bags.delivery_id',
                'herbs.item_id',
                'herbs.supplier_id as herb_supplier_id',
                'deliveries.supplier_id as delivery_supplier_id',
                'deliveries.bio_inspection',
            ])
            ->orderBy('bags.id')
            ->get();

        $unresolvable = $bags->filter(fn (object $bag): bool => $this->supplierOf($bag, $suppliers) === null);

        if ($unresolvable->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot resolve a supplier for bags #'.$unresolvable->pluck('id')->implode(', #')
                .'. Assign their delivery or herb to an existing supplier, then rerun the migration.'
            );
        }

        // The unique index is case- and trailing-space-insensitive on MariaDB,
        // so group the same way; the first spelling seen names the lot.
        $lots = $bags->groupBy(fn (object $bag): string => implode('|', [
            $bag->item_id,
            $this->supplierOf($bag, $suppliers),
            mb_strtolower(trim((string) $bag->charge)),
        ]));

        foreach ($lots as $lotBags) {
            $first = $lotBags->first();
            $now = now();

            $lotId = DB::table('lots')->insertGetId([
                'item_id' => $first->item_id,
                'supplier_id' => $this->supplierOf($first, $suppliers),
                'supplier_lot_number' => trim((string) $first->charge),
                'status' => $this->awaitsInspection($lotBags, $usedBags) ? 'quality_inspection' : 'unrestricted',
                'is_organic' => $lotBags->every(fn (object $bag): bool => (bool) $bag->bio),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($lotBags->pluck('id')->chunk(500) as $ids) {
                DB::table('bags')->whereIn('id', $ids->all())->update(['lot_id' => $lotId]);
            }
        }
    }

    /**
     * The delivery's supplier, falling back to the herb's default supplier;
     * null when neither points at an existing supplier.
     *
     * @param  Collection<int, int>  $suppliers  supplier id => index
     */
    private function supplierOf(object $bag, Collection $suppliers): ?int
    {
        foreach ([$bag->delivery_supplier_id, $bag->herb_supplier_id] as $candidate) {
            if ($candidate !== null && $suppliers->has($candidate)) {
                return (int) $candidate;
            }
        }

        return null;
    }

    /**
     * A lot is still awaiting inspection when none of its deliveries was
     * released and nothing has been drawn from any of its bags yet.
     *
     * @param  Collection<int, object>  $lotBags
     * @param  Collection<int, int>  $usedBags  bag id => index
     */
    private function awaitsInspection(Collection $lotBags, Collection $usedBags): bool
    {
        if ($lotBags->contains(fn (object $bag): bool => $usedBags->has($bag->id))) {
            return false;
        }

        $deliveries = $lotBags->filter(fn (object $bag): bool => $bag->delivery_id !== null);

        return $deliveries->isNotEmpty() && $deliveries->every(
            fn (object $bag): bool => ! (bool) (json_decode((string) $bag->bio_inspection, true)['approved'] ?? false)
        );
    }
};
