<?php

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Actions\PostStocktake;
use App\Domain\Stock\Actions\ReceivePooledStock;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Support\PooledStock;
use App\Domain\Stock\Support\Thousandths;
use App\Filament\Pages\Inventur;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-05 10:00:00');
    $this->actingAs(operatorUser());

    $this->material = materialNamed('Material A');
    [$this->first, $this->second] = receivedOn('2026-11-02', [
        [$this->material, 'A-1', 1000],
        [$this->material, 'A-2', 1000],
    ])->all();
});

afterEach(function () {
    expectLedgerReconciles();
});

function stocktakeDocuments(): int
{
    return StockDocument::query()->where('reason', StockMovementReason::Stocktake->value)->count();
}

describe('the page', function () {
    it('lists every open container and packaging item with its expected stock', function () {
        Item::createPackaging('Pouch S');

        Livewire::test(Inventur::class)
            ->assertOk()
            ->assertSee('Material A')
            ->assertSee('A-1')
            ->assertSee('A-2')
            ->assertSee('Pouch S')
            ->assertSee('Inventur buchen')
            ->assertDontSee('@js(', escape: false)
            ->assertSet("counts.c{$this->first->id}", '')
            ->assertActionExists('book')
            ->mountAction('book')
            ->assertSchemaStateSet(['note' => 'Inventur 05.12.2026']);
    });

    it('clears every entered count on reset', function () {
        Livewire::test(Inventur::class)
            ->set("counts.c{$this->first->id}", '900')
            ->call('clearCounts')
            ->assertSet("counts.c{$this->first->id}", '')
            ->assertSet('generation', 1);

        expect(stocktakeDocuments())->toBe(0);
    });

    it('leaves closed containers out', function () {
        app(PostStocktake::class)->execute([$this->second->id => 0]);

        Livewire::test(Inventur::class)
            ->assertSee('A-1')
            ->assertDontSee('A-2');
    });
});

describe('booking a count', function () {
    it('adjusts only the counted containers that differ', function () {
        Livewire::test(Inventur::class)
            ->set("counts.c{$this->first->id}", '950')
            ->callAction('book')
            ->assertNotified('Inventur gebucht')
            ->assertSet("counts.c{$this->first->id}", '');

        $document = StockDocument::query()->where('reason', StockMovementReason::Stocktake->value)->sole();

        expect($document->type)->toBe(StockDocumentType::Adjustment)
            ->and($document->actor_source)->toBe(ActorSource::Ui)
            ->and($document->note)->toBe('Inventur 05.12.2026')
            ->and($document->actor_id)->toBe(operatorUser()->id)
            ->and(containerOnHand($this->first))->toBe('950.000')
            ->and(containerOnHand($this->second))->toBe('1000.000');
    });

    it('accepts decimal commas and books surplus', function () {
        Livewire::test(Inventur::class)
            ->set("counts.c{$this->first->id}", '1.012,5')
            ->callAction('book', ['note' => 'Quartalsinventur']);

        expect(containerOnHand($this->first))->toBe('1012.500')
            ->and(StockDocument::query()->where('reason', StockMovementReason::Stocktake->value)->value('note'))->toBe('Quartalsinventur');
    });

    it('closes a container counted at zero', function () {
        Livewire::test(Inventur::class)
            ->set("counts.c{$this->second->id}", '0')
            ->callAction('book')
            ->assertNotified('Inventur gebucht');

        $loss = StockDocument::query()->where('type', StockDocumentType::Loss->value)->sole();

        expect($this->second->fresh()->status)->toBe(ContainerStatus::Closed)
            ->and($loss->reason)->toBe(StockMovementReason::Stocktake)
            ->and(containerOnHand($this->second))->toBe('0.000')
            ->and($this->first->fresh()->isOpen())->toBeTrue();
    });

    it('skips counts that match the stock', function () {
        Livewire::test(Inventur::class)
            ->set("counts.c{$this->first->id}", '1000')
            ->set("counts.c{$this->second->id}", '1000,0')
            ->callAction('book')
            ->assertNotified('Keine Abweichungen');

        expect(stocktakeDocuments())->toBe(0);
    });

    it('refuses an invalid entry without booking anything', function () {
        Livewire::test(Inventur::class)
            ->set("counts.c{$this->first->id}", '900')
            ->set("counts.c{$this->second->id}", 'zwölf')
            ->callAction('book')
            ->assertNotified('Ungültige Eingabe');

        expect(stocktakeDocuments())->toBe(0)
            ->and(containerOnHand($this->first))->toBe('1000.000');
    });

    it('summarises the booking in the confirmation', function () {
        Livewire::test(Inventur::class)
            ->set("counts.c{$this->first->id}", '950')
            ->set("counts.c{$this->second->id}", '0')
            ->mountAction('book')
            ->assertMountedActionModalSee('2 Anpassungen · Gebinde −1.050 g · 1 Gebinde wird geschlossen.');
    });

    it('counts quarantined containers where they are', function () {
        $held = receivedOn('2026-11-03', [[$this->material, 'Q-1', 500]], inspection: ['approved' => false])->first();

        Livewire::test(Inventur::class)
            ->set("counts.c{$held->id}", '480')
            ->callAction('book');

        expect(containerOnHand($held, LocationCode::Quarantine))->toBe('480.000')
            ->and(containerOnHand($held))->toBe('0.000');
    });

    it('counts pooled packaging', function () {
        $pouch = Item::createPackaging('Pouch S');
        app(ReceivePooledStock::class)->execute($pouch, 300);

        Livewire::test(Inventur::class)
            ->set("counts.p{$pouch->id}", '288')
            ->set("counts.c{$this->first->id}", '990')
            ->callAction('book')
            ->assertNotified('Inventur gebucht');

        expect(PooledStock::onHand($pouch) / Thousandths::SCALE)->toEqual(288)
            ->and(containerOnHand($this->first))->toBe('990.000')
            ->and(stocktakeDocuments())->toBe(2);
    });
});

describe('the stocktake action', function () {
    it('rolls back every count when one is refused', function () {
        app(PostStocktake::class)->execute([$this->second->id => 0]);

        expect(fn () => app(PostStocktake::class)->execute([$this->first->id => 900, $this->second->id => 10]))
            ->toThrow(DomainException::class, 'nicht mehr offen');

        expect(containerOnHand($this->first))->toBe('1000.000');
    });

    it('reports expected, counted and the difference per position', function () {
        $lines = app(PostStocktake::class)->execute([$this->first->id => 1000, $this->second->id => '987.5']);

        expect($lines)->toHaveCount(2)
            ->and($lines[0]->changed())->toBeFalse()
            ->and($lines[0]->document)->toBeNull()
            ->and($lines[1]->delta())->toBe(-12500)
            ->and($lines[1]->document->type)->toBe(StockDocumentType::Adjustment);
    });

    it('refuses a negative count', function () {
        expect(fn () => app(PostStocktake::class)->execute([$this->first->id => -1]))
            ->toThrow(DomainException::class, 'nicht negativ');
    });
});
