<?php

use App\Filament\Resources\Deliveries\Pages\CreateDelivery;
use App\Models\Supplier;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->operator = operatorUser();
    $this->actingAs($this->operator);
});

describe('delivery form defaults', function () {
    it('falls back to the signed-in user and no supplier when the usual defaults are missing', function () {
        Livewire::test(CreateDelivery::class)
            ->assertOk()
            ->assertSet('data.user_id', $this->operator->id)
            ->assertSet('data.supplier_id', null);
    });

    it('preselects Marcus Wagner as recipient and Galke as supplier when they exist', function () {
        $marcus = User::create([
            'name' => 'Marcus Wagner',
            'email' => 'marcus@example.test',
            'password' => bcrypt('secret'),
        ]);
        $galke = Supplier::factory()->create(['shortname' => 'Galke']);

        Livewire::test(CreateDelivery::class)
            ->assertSet('data.user_id', $marcus->id)
            ->assertSet('data.supplier_id', $galke->id);
    });
});
