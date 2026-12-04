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
    it('defaults the recipient to the signed-in user and leaves the supplier open', function () {
        Supplier::factory()->count(2)->create();

        Livewire::test(CreateDelivery::class)
            ->assertOk()
            ->assertSet('data.user_id', $this->operator->id)
            ->assertSet('data.supplier_id', null);
    });

    it('picks whoever is signed in as the recipient', function () {
        $colleague = User::create([
            'name' => 'Colleague',
            'email' => 'colleague@example.test',
            'password' => bcrypt('secret'),
        ]);
        $this->actingAs($colleague);

        Livewire::test(CreateDelivery::class)
            ->assertSet('data.user_id', $colleague->id);
    });
});
