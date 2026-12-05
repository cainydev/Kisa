<?php

namespace App\Providers;

use App\Domain\Catalog\Models\Item;
use App\Domain\Catalog\Models\RecipeVersion;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Models\Bottle;
use App\Models\Delivery;
use App\Models\Product;
use App\Policies\BottlePolicy;
use App\Policies\DeliveryPolicy;
use App\Policies\ItemPolicy;
use App\Policies\LotPolicy;
use App\Policies\ProductionBatchPolicy;
use App\Policies\ProductPolicy;
use App\Policies\RecipeVersionPolicy;
use App\Policies\StockContainerPolicy;
use App\Policies\StockDocumentPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        StockDocument::class => StockDocumentPolicy::class,
        RecipeVersion::class => RecipeVersionPolicy::class,
        ProductionBatch::class => ProductionBatchPolicy::class,
        StockContainer::class => StockContainerPolicy::class,
        Delivery::class => DeliveryPolicy::class,
        Bottle::class => BottlePolicy::class,
        Item::class => ItemPolicy::class,
        Lot::class => LotPolicy::class,
        Product::class => ProductPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();
    }
}
