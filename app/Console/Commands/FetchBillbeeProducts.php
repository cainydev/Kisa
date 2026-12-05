<?php

namespace App\Console\Commands;

use App\Facades\Billbee;
use App\Models\Variant;
use App\Services\Billbee\SyncVariantStock;
use BillbeeDe\BillbeeAPI\Exception\RateLimitException;
use BillbeeDe\BillbeeAPI\Model\Product;
use BillbeeDe\BillbeeAPI\Query\ProductQuery;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\Log;

class FetchBillbeeProducts extends Command implements Isolatable
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'billbee:products {--perpage=100 : Page size when fetching}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetches products from Billbee and updates local stock/EAN';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Fetching products from Billbee...');

        $page = 1;
        $pageSize = (int) $this->option('perpage');
        $baseQuery = (new ProductQuery)->pageSize($pageSize);

        try {
            $firstResponse = Billbee::products()->where($baseQuery->page($page))->page();
            $totalRows = $firstResponse->paging->totalRows ?? 0;

            $bar = $this->output->createProgressBar($totalRows);
            $bar->start();

            do {
                try {
                    $response = ($page === 1 && isset($firstResponse))
                        ? $firstResponse
                        : Billbee::products()->where($baseQuery->page($page))->page();

                    foreach ($response->all() as $billbeeProduct) {
                        $this->syncProduct($billbeeProduct);
                        $bar->advance();
                    }

                    $totalPages = $response->paging->totalPages ?? 1;
                    $page = ($page < $totalPages) ? $page + 1 : false;

                    unset($response);

                } catch (RateLimitException $e) {
                    $this->warn("\nAPI rate limit exceeded. Pausing...");
                    sleep($e->retryAfter ?? 2);

                    continue;
                } catch (Exception $e) {
                    $this->error("\nError on page {$page}: ".$e->getMessage());
                    Log::error($e);

                    return self::FAILURE;
                }

            } while ($page !== false);

            $bar->finish();
            $this->newLine(2);
            $this->info('Done.');

            return self::SUCCESS;

        } catch (Exception $e) {
            $this->error('Critical error: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Updates every variant with the product's SKU.
     */
    private function syncProduct(Product $product): void
    {
        if (empty($product->sku)) {
            return;
        }

        $syncStock = app(SyncVariantStock::class);

        Variant::where('sku', $product->sku)->get()->each(
            fn (Variant $variant) => $syncStock->apply($variant, $product->stockCurrent, $product->id, $product->ean)
        );
    }
}
