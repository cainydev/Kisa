<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->container = containerOf(materialNamed('Material A'), 1000);
});

/**
 * The raw JSON stored in the metadata column.
 */
function storedMetadata(int $containerId): ?string
{
    return DB::table('stock_containers')->where('id', $containerId)->value('metadata');
}

describe('steaming date', function () {
    it('starts without metadata', function () {
        expect($this->container->metadata)->toBeNull()
            ->and($this->container->steamed)->toBeNull();
    });

    it('persists the steaming date in the metadata', function () {
        $this->container->update(['steamed' => '2026-10-01']);

        $fresh = $this->container->fresh();

        expect($fresh->metadata)->toBe(['steamed' => '2026-10-01'])
            ->and($fresh->steamed->toDateString())->toBe('2026-10-01');
    });

    it('stores null again once the steaming date is cleared', function () {
        $this->container->update(['steamed' => '2026-10-01']);

        $this->container->fresh()->update(['steamed' => null]);

        expect($this->container->fresh()->metadata)->toBeNull()
            ->and(storedMetadata($this->container->id))->toBeNull();
    });

    it('keeps other metadata when the steaming date is cleared', function () {
        $this->container->update(['metadata' => ['origin' => 'EG']]);
        $this->container->fresh()->update(['steamed' => '2026-10-01']);

        $this->container->fresh()->update(['steamed' => '']);

        expect($this->container->fresh()->metadata)->toBe(['origin' => 'EG']);
    });
});
