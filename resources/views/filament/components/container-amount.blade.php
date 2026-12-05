{{-- A container's ledger breakdown as the shared amount bar. --}}
@php
    /** @var \App\Domain\Stock\DTOs\ContainerBreakdown|null $breakdown */
@endphp
@if ($breakdown)
    <div class="flex flex-col gap-2">
        <x-container-amount-bar
            :total="$breakdown->initial"
            :trashed="$breakdown->trashed"
            :used="$breakdown->used"
            :free="$breakdown->free"
        />
        <x-container-amount-bar-legend />
    </div>
@endif
