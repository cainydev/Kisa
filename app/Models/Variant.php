<?php

namespace App\Models;

use App\Domain\Catalog\DTOs\StockSnapshot;
use App\Domain\Catalog\Enums\StockSource;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Catalog\Models\Item;
use App\Facades\Billbee;
use App\Support\Stats\VariantStats;
use BillbeeDe\BillbeeAPI\Exception\QuotaExceededException;
use BillbeeDe\BillbeeAPI\Model\Product as BillbeeProduct;
use BillbeeDe\BillbeeAPI\Type\ProductLookupBy;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Log;
use Throwable;

class Variant extends Model
{
    protected $guarded = [];

    /**
     * Always queries the related product
     *
     * @var string[]
     */
    protected $with = ['product'];

    protected function casts(): array
    {
        return [
            'stats' => VariantStats::class,
            'stock_synced_at' => 'immutable_datetime',
        ];
    }

    /**
     * Initializes the variant with billbee data
     */
    public static function booted(): void
    {
        static::creating(function (Variant $variant): void {
            if ($variant->item_id === null) {
                $variant->item_id = Item::createFinishedGood()->id;
            }
        });

        static::created(function (Variant $variant) {
            try {
                if ($billbeeProduct = $variant->fetchBillbeeProduct()) {
                    $variant->stock = $billbeeProduct->stockCurrent;
                    $variant->sku = $billbeeProduct->sku;
                    $variant->ean = $billbeeProduct->ean;
                    $variant->saveQuietly();
                }
            } catch (QuotaExceededException $e) {
                Log::warning("Billbee quota exceeded while initializing variant {$variant->id}: {$e->getMessage()}");
            } catch (Throwable $e) {
                Log::error("Error initializing variant {$variant->id} with Billbee: {$e->getMessage()}");
            }
        });
    }

    /**
     * Try to find the billbee product.
     *
     * @throws QuotaExceededException
     */
    public function fetchBillbeeProduct(): ?BillbeeProduct
    {
        $billbeeProductData = null;

        if ($this->billbee_id) {
            try {
                $response = Billbee::products()->getProduct($this->billbee_id);
                if ($response->errorCode === 0 && $response->data !== null) {
                    $billbeeProductData = $response->data;
                }
            } catch (QuotaExceededException $e) {
                throw $e;
            } catch (Throwable $e) {
                Log::warning("Error fetching Billbee product by ID {$this->billbee_id} for variant {$this->id}: {$e->getMessage()}");
            }
        }

        if ($billbeeProductData === null && $this->sku) {
            try {
                $response = Billbee::products()->getProduct($this->sku, ProductLookupBy::SKU);
                if ($response->errorCode === 0 && $response->data !== null) {
                    $billbeeProductData = $response->data;
                    $this->billbee_id = $billbeeProductData->id; // Set/update billbee_id
                    $this->saveQuietly();
                } else {
                    Log::info("Billbee product not found by SKU {$this->sku} for variant {$this->id}. Error code: {$response->errorCode}");

                    return null;
                }
            } catch (QuotaExceededException $e) {
                throw $e; // Re-throw
            } catch (Throwable $e) {
                Log::error("Error fetching Billbee product by SKU {$this->sku} for variant {$this->id}: {$e->getMessage()}");

                return null;
            }
        }

        if ($billbeeProductData === null) {
            return null;
        }

        return $billbeeProductData;
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * The variant's stock as last synced from Billbee, which owns it.
     */
    public function stockSnapshot(): StockSnapshot
    {
        return new StockSnapshot(
            (float) ($this->stock ?? 0),
            UnitOfMeasure::Piece,
            StockSource::External,
            $this->stock_synced_at,
        );
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function bottles(): BelongsToMany
    {
        return $this->belongsToMany(Bottle::class);
    }

    public function positions(): HasMany
    {
        return $this->hasMany(BottlePosition::class);
    }

    public function orderPositions(): HasMany
    {
        return $this->hasMany(OrderPosition::class);
    }

    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(Order::class, 'order_positions');
    }

    public function labels(): MorphMany
    {
        return $this->morphMany(Label::class, 'labelable');
    }

    public function herbsNeededFor(int $amount): iterable
    {
        return $this->product
            ->recipeIngredients
            ->pluck('percentage', 'herb_id')
            ->map(fn ($percentage) => $this->size * ($percentage / 100.0) * $amount);
    }

    public function name(): Attribute
    {
        return new Attribute(get: fn () => "{$this->product->name} {$this->size}g");
    }
}
