<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The double-entry inventory ledger: locations, immutable documents and
 * their signed entries, and the materialised never-negative balances of the
 * internal locations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_locations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 64);
            $table->string('type', 16);
            $table->boolean('allow_negative')->default(false);
            $table->timestamps();
        });

        $now = now();
        DB::table('stock_locations')->insert(array_map(fn (array $location): array => [
            ...$location,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            ['code' => 'warehouse', 'name' => 'Lager', 'type' => 'internal', 'allow_negative' => false],
            ['code' => 'quarantine', 'name' => 'Quarantäne', 'type' => 'internal', 'allow_negative' => false],
            ['code' => 'supplier', 'name' => 'Lieferant', 'type' => 'virtual', 'allow_negative' => true],
            ['code' => 'production', 'name' => 'Produktion', 'type' => 'virtual', 'allow_negative' => true],
            ['code' => 'scrap', 'name' => 'Verlust / Ausschuss', 'type' => 'virtual', 'allow_negative' => true],
            ['code' => 'adjustment', 'name' => 'Bestandskorrektur', 'type' => 'virtual', 'allow_negative' => true],
        ]));

        Schema::create('stock_documents', function (Blueprint $table) {
            $table->id();
            $table->string('document_number', 32)->unique();
            $table->string('type', 32)->index();
            $table->string('reason', 64)->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamp('posted_at');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete()->cascadeOnUpdate();
            $table->string('actor_source', 16)->default('ui');
            $table->string('reference_type', 64)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->foreignId('reverses_document_id')->nullable()->unique()
                ->constrained('stock_documents')->restrictOnDelete()->cascadeOnUpdate();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['reference_type', 'reference_id']);
            $table->index(['type', 'occurred_at']);
        });

        Schema::create('stock_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_document_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('location_id')->constrained('stock_locations')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('item_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('lot_id')->nullable()->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('bag_id')->nullable()->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->decimal('quantity', 12, 3);
            $table->timestamp('occurred_at')->index();
            $table->timestamp('created_at');

            $table->index(['item_id', 'location_id', 'occurred_at']);
            $table->index(['bag_id', 'location_id']);
            $table->index(['lot_id', 'location_id']);
        });

        Schema::create('stock_balances', function (Blueprint $table) {
            $table->id();
            $table->string('balance_key', 128)->unique();
            $table->foreignId('location_id')->constrained('stock_locations')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('item_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('lot_id')->nullable()->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('bag_id')->nullable()->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->decimal('quantity_on_hand', 12, 3)->default(0);
            $table->timestamp('updated_at');

            $table->index(['item_id', 'location_id']);
            $table->index(['lot_id', 'location_id']);
            $table->index(['bag_id', 'location_id']);
        });

        $this->forbidNegativeBalances();
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_balances');
        Schema::dropIfExists('stock_ledger_entries');
        Schema::dropIfExists('stock_documents');
        Schema::dropIfExists('stock_locations');
    }

    /**
     * The database itself refuses a negative balance. MariaDB enforces a CHECK
     * constraint; SQLite cannot add one to an existing table, so it gets
     * triggers that abort the same writes.
     */
    private function forbidNegativeBalances(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $event) {
                $name = 'stock_balances_non_negative_'.strtolower($event);

                DB::statement(<<<SQL
                    CREATE TRIGGER {$name} BEFORE {$event} ON stock_balances
                    WHEN NEW.quantity_on_hand < 0
                    BEGIN
                        SELECT RAISE(ABORT, 'CHECK constraint failed: stock_balances_quantity_non_negative');
                    END
                    SQL);
            }

            return;
        }

        DB::statement('ALTER TABLE stock_balances ADD CONSTRAINT stock_balances_quantity_non_negative CHECK (quantity_on_hand >= 0)');
    }
};
