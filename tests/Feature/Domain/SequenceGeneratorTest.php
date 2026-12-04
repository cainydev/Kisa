<?php

use App\Domain\Shared\Models\NumberSequence;
use App\Domain\Shared\Services\SequenceGenerator;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sequences = app(SequenceGenerator::class);
});

describe('sequence generator', function () {
    it('counts up from one per key', function () {
        expect([
            $this->sequences->next('stock_doc:2026'),
            $this->sequences->next('stock_doc:2026'),
            $this->sequences->next('stock_doc:2026'),
        ])->toBe([1, 2, 3])
            ->and(NumberSequence::find('stock_doc:2026')->last_value)->toBe(3);
    });

    it('keeps independent keys apart', function () {
        $this->sequences->next('stock_doc:2026');
        $this->sequences->next('stock_doc:2026');

        expect($this->sequences->next('stock_doc:2027'))->toBe(1)
            ->and($this->sequences->next('stock_doc:2026'))->toBe(3);
    });

    it('formats a zero-padded document number', function () {
        expect($this->sequences->nextFormatted('stock_doc:2026', 'DOC-2026-', 6))->toBe('DOC-2026-000001')
            ->and($this->sequences->nextFormatted('stock_doc:2026', 'DOC-2026-', 6))->toBe('DOC-2026-000002');
    });

    it('appends an unpadded sequence to a date prefix', function () {
        expect($this->sequences->nextFormatted('batch_charge:261204', '261204'))->toBe('2612041')
            ->and($this->sequences->nextFormatted('batch_charge:261204', '261204'))->toBe('2612042');
    });

    it('lets the number outgrow its padding', function () {
        NumberSequence::create(['key' => 'tiny', 'last_value' => 99]);

        expect($this->sequences->nextFormatted('tiny', 'T', 2))->toBe('T100');
    });

    it('continues from an existing sequence row', function () {
        NumberSequence::create(['key' => 'stock_doc:2026', 'last_value' => 41]);

        expect($this->sequences->next('stock_doc:2026'))->toBe(42);
    });

    it('works inside an outer transaction', function () {
        $numbers = DB::transaction(fn (): array => [
            $this->sequences->next('nested'),
            DB::transaction(fn (): int => $this->sequences->next('nested')),
        ]);

        expect($numbers)->toBe([1, 2])
            ->and($this->sequences->next('nested'))->toBe(3);
    });

    it('rolls a number back with the outer transaction that failed', function () {
        try {
            DB::transaction(function (): void {
                $this->sequences->next('rolled');

                throw new RuntimeException('Buchung fehlgeschlagen');
            });
        } catch (RuntimeException) {
        }

        expect($this->sequences->next('rolled'))->toBe(1);
    });
});
