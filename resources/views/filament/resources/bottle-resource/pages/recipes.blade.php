<x-filament-panels::page>
    @if ($this->batches->isEmpty())
        <x-filament::section>
            <x-filament::section.heading>Keine Positionen hinzugefügt</x-filament::section.heading>
            <x-filament::section.description>
                Füge in der Abfüllung Positionen hinzu, um hier Gebinde zuzuweisen.
            </x-filament::section.description>
        </x-filament::section>
    @else
        <x-filament::tabs class="w-full">
            @foreach ($this->batches as $batch)
                <x-filament::tabs.item
                    wire:key="batch-tab-{{ $batch->id }}"
                    wire:click="selectBatch({{ $batch->id }})"
                    :active="$activeBatchId === $batch->id"
                    :icon="$this->tabIcon($batch)"
                    :badge="$this->tabBadge($batch)"
                    :badge-color="$this->tabBadgeColor($batch)">
                    {{ $batch->product->name }}
                </x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>

        @if ($this->activeBatch?->printed_number_unverified)
            <div>
                <x-filament::badge color="warning" icon="heroicon-o-exclamation-triangle"
                                   tooltip="Die gedruckte Charge dieses historischen Ansatzes ließ sich nicht eindeutig den verwendeten Gebinden zuordnen.">
                    Historische Charge unvollständig
                </x-filament::badge>
            </div>
        @endif

        {{-- Switching tabs fades the mix only when the server is slow to answer. --}}
        <div class="flex flex-col gap-6 transition-opacity duration-200"
             wire:loading.delay.class="opacity-50"
             wire:target="selectBatch">
            {{ $this->table }}

            @if ($this->activeBatch)
                <livewire:batch-material-picker
                    :batch-id="$this->activeBatch->id"
                    wire:key="picker-{{ $this->activeBatch->id }}-{{ $this->activeBatch->status->value }}"/>
            @endif
        </div>
    @endif
</x-filament-panels::page>
