<?php

use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Models\Lot;
use App\Models\Bag;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->alpha = Supplier::factory()->create(['shortname' => 'Alpha Supply']);
    $this->materialA = materialNamed('Material A');
});

describe('lot resolution', function () {
    it('groups containers of one supplier charge across deliveries into one lot', function () {
        $first = containerOf($this->materialA, 1000, [
            'charge' => '57989',
            'bestbefore' => '2027-03-31',
            'delivery_id' => deliveryOn('2026-01-10', $this->alpha)->id,
        ]);
        $second = containerOf($this->materialA, 500, [
            'charge' => ' 57989 ',
            'bestbefore' => '2027-06-30',
            'delivery_id' => deliveryOn('2026-03-15', $this->alpha)->id,
        ]);

        $lot = $first->lot;

        expect(Lot::count())->toBe(1)
            ->and($second->lot_id)->toBe($lot->id)
            ->and($lot->item_id)->toBe($this->materialA->item_id)
            ->and($lot->supplier_id)->toBe($this->alpha->id)
            ->and($lot->supplier_lot_number)->toBe('57989')
            ->and($lot->status)->toBe(LotStatus::Unrestricted)
            ->and($lot->is_organic)->toBeTrue()
            ->and($first->bestbefore->toDateString())->toBe('2027-03-31')
            ->and($second->bestbefore->toDateString())->toBe('2027-06-30');
    });

    it('matches the supplier charge case-insensitively', function () {
        $delivery = deliveryOn('2026-01-10', $this->alpha);

        $lower = containerOf($this->materialA, 1000, ['charge' => 'ab-12', 'delivery_id' => $delivery->id]);
        $upper = containerOf($this->materialA, 1000, ['charge' => 'AB-12', 'delivery_id' => $delivery->id]);

        expect($upper->lot_id)->toBe($lower->lot_id);
    });

    it('keeps the same charge of two herbs in separate lots', function () {
        $delivery = deliveryOn('2026-01-10', $this->alpha);

        $materialA = containerOf($this->materialA, 1000, ['charge' => '57989', 'delivery_id' => $delivery->id]);
        $materialB = containerOf(materialNamed('Material B'), 1000, ['charge' => '57989', 'delivery_id' => $delivery->id]);

        expect($materialB->lot_id)->not->toBe($materialA->lot_id)
            ->and(Lot::count())->toBe(2);
    });

    it('keeps the same charge of two suppliers in separate lots', function () {
        $alpha = containerOf($this->materialA, 1000, ['charge' => '33223', 'delivery_id' => deliveryOn('2026-01-10', $this->alpha)->id]);
        $other = containerOf($this->materialA, 1000, ['charge' => '33223', 'delivery_id' => deliveryOn('2026-01-10')->id]);

        expect($other->lot_id)->not->toBe($alpha->lot_id)
            ->and($other->lot->supplier_id)->toBe($other->delivery->supplier_id);
    });

    it('falls back to the herb supplier for a bag without delivery', function () {
        $bag = containerOf($this->materialA, 1000, ['charge' => 'LOSE-1']);

        expect($bag->lot->supplier_id)->toBe($this->materialA->supplier_id);
    });

    it('records a conventional first container as a non-organic lot', function () {
        $bag = containerOf($this->materialA, 1000, ['charge' => 'KONV-1', 'bio' => false]);

        expect($bag->lot->is_organic)->toBeFalse();
    });

    it('keeps a lot assigned explicitly', function () {
        $lot = Lot::resolveFor($this->materialA->item_id, $this->alpha->id, 'VORAB');

        expect(containerOf($this->materialA, 1000, ['charge' => 'ANDERS', 'lot_id' => $lot->id])->lot_id)->toBe($lot->id);
    });

    it('returns the lot a concurrent request created first', function () {
        $winner = null;

        // Simulate the other request inserting the same lot between this
        // request's lookup and its insert.
        Lot::creating(function (Lot $lot) use (&$winner): void {
            $winner ??= DB::table('lots')->insertGetId([
                'item_id' => $lot->item_id,
                'supplier_id' => $lot->supplier_id,
                'supplier_lot_number' => $lot->supplier_lot_number,
                'status' => LotStatus::Unrestricted->value,
                'is_organic' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $lot = Lot::resolveFor($this->materialA->item_id, $this->alpha->id, 'RACE-1');

        expect($lot->id)->toBe($winner)
            ->and(Lot::count())->toBe(1);
    });

    it('applies the default status only to a new lot', function () {
        $lot = Lot::resolveFor($this->materialA->item_id, $this->alpha->id, 'QS-1', defaultStatus: LotStatus::QualityInspection);
        $same = Lot::resolveFor($this->materialA->item_id, $this->alpha->id, 'QS-1', defaultStatus: LotStatus::Blocked);

        expect($same->is($lot))->toBeTrue()
            ->and($same->status)->toBe(LotStatus::QualityInspection);
    });
});

describe('lot integrity', function () {
    it('lists discarded containers among its bags', function () {
        $delivery = deliveryOn('2026-01-10', $this->alpha);
        $kept = containerOf($this->materialA, 1000, ['charge' => '57989', 'delivery_id' => $delivery->id]);
        $discarded = containerOf($this->materialA, 1000, ['charge' => '57989', 'delivery_id' => $delivery->id]);
        $discarded->discard();

        expect($kept->lot->bags->pluck('id')->all())->toEqualCanonicalizing([$kept->id, $discarded->id]);
    });

    it('cannot be deleted', function () {
        $lot = containerOf($this->materialA, 1000, ['charge' => '57989'])->lot;

        expect(fn () => $lot->delete())->toThrow(LogicException::class, 'Lots cannot be deleted.');
        expect(Lot::whereKey($lot->id)->exists())->toBeTrue();
    });

    it('lets only unrestricted stock be consumed', function () {
        expect(LotStatus::Unrestricted->canConsume())->toBeTrue()
            ->and(LotStatus::QualityInspection->canConsume())->toBeFalse()
            ->and(LotStatus::Blocked->canConsume())->toBeFalse();
    });

    it('refuses a bag whose herb does not exist', function () {
        $bag = Bag::make([
            'herb_id' => 999999,
            'charge' => 'X',
            'size' => 1000,
            'specification' => 'geschnitten',
            'bestbefore' => '2027-01-01',
        ]);

        expect(fn () => $bag->save())->toThrow(DomainException::class, 'needs a herb and a supplier');
    });
});
