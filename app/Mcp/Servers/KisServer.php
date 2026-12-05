<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AddContainersToDeliveryTool;
use App\Mcp\Tools\AdjustContainerStockTool;
use App\Mcp\Tools\AdjustPackagingStockTool;
use App\Mcp\Tools\ApproveDeliveryInspectionTool;
use App\Mcp\Tools\BlockLotTool;
use App\Mcp\Tools\CloseContainersTool;
use App\Mcp\Tools\CompleteProductionBatchTool;
use App\Mcp\Tools\CreateCertificateTool;
use App\Mcp\Tools\CreateControlBodyTool;
use App\Mcp\Tools\CreateDeliveryTool;
use App\Mcp\Tools\CreateItemTool;
use App\Mcp\Tools\CreateProductionRunTool;
use App\Mcp\Tools\CreateProductTool;
use App\Mcp\Tools\CreateSupplierTool;
use App\Mcp\Tools\CreateVariantTool;
use App\Mcp\Tools\FindContainerByLotTool;
use App\Mcp\Tools\FindContainersByItemTool;
use App\Mcp\Tools\GetDeliveryTool;
use App\Mcp\Tools\GetItemTool;
use App\Mcp\Tools\GetMassBalanceTool;
use App\Mcp\Tools\GetOperationalStatusTool;
use App\Mcp\Tools\GetProductionRunTool;
use App\Mcp\Tools\GetProductTool;
use App\Mcp\Tools\GetSupplierTool;
use App\Mcp\Tools\GetVariantTool;
use App\Mcp\Tools\ItemsToReorderTool;
use App\Mcp\Tools\ListControlBodiesTool;
use App\Mcp\Tools\ListDeliveriesTool;
use App\Mcp\Tools\ListItemsTool;
use App\Mcp\Tools\ListProductionRunsTool;
use App\Mcp\Tools\ListProductsTool;
use App\Mcp\Tools\ListStockMovementsTool;
use App\Mcp\Tools\ListSuppliersTool;
use App\Mcp\Tools\ReceivePackagingStockTool;
use App\Mcp\Tools\RecordStockLossTool;
use App\Mcp\Tools\ReleaseLotTool;
use App\Mcp\Tools\RequestUploadUrlTool;
use App\Mcp\Tools\SetProductRecipeTool;
use App\Mcp\Tools\StockOverviewTool;
use App\Mcp\Tools\TraceChargeTool;
use App\Mcp\Tools\UpdateProductionBatchTool;
use App\Mcp\Tools\UploadBatchOutputStockTool;
use App\Mcp\Tools\VariantsToProduceTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('KISA')]
#[Version('0.1.0')]
#[Instructions(<<<'TXT'
KISA is an EU-organic batch production, inventory and traceability system. Use
these tools to read and manage raw materials, suppliers and their organic
certificates, deliveries of supplier lots in containers, products and their
recipes, product variants, and to answer stock/traceability questions.

Conventions:
- Items are raw materials (Rohstoffe) or packaging (Verpackung); containers
  (Gebinde) hold one supplier lot (Charge) of a raw material and are received
  with a delivery.
- You may refer to materials, suppliers and products by name/shortname, not just id.
- Control bodies are identified by their öko-code (e.g. "DE-ÖKO-001").
- Amounts are in grams unless stated otherwise; packaging is in pieces.
- Organic certificates are frozen onto deliveries as an audit snapshot; creating
  a delivery resolves and attaches the supplier's valid certificate automatically.
- Production: plan a run with create-production-run (one draft batch per
  product), allocate released containers per material with
  update-production-batch (by container id or lot number; quarantined or
  blocked lots are refused), then complete-production-batch to post it and get
  the printed lot number for the labels. Uploading the units to Billbee is a
  separate, explicit step: upload-batch-output-stock. Packaging that a
  variant uses per unit is drawn automatically when a batch is posted.
- Daily briefing: get-operational-status lists what needs attention (Billbee
  push problems, quarantine, expiring containers, urgent reorders, open runs).
- Quality: approve-delivery-inspection releases a delivery's quarantined
  containers; block-lot / release-lot lock or unlock a supplier lot.
- Stocktake: adjust-container-stock books one or many counted containers in
  one call (counted_grams 0 closes a container); record-stock-loss books a
  partial loss. Every booking is a ledger document; list-stock-movements and
  get-mass-balance read the ledger back.
- Packaging (pouches, labels, ...) is counted in pieces as pooled stock without
  lots: create it with create-item type packaging, then
  receive-packaging-stock and adjust-packaging-stock.
TXT)]
class KisServer extends Server
{
    protected array $tools = [
        // Raw materials
        ListItemsTool::class,
        GetItemTool::class,
        CreateItemTool::class,
        ItemsToReorderTool::class,
        ReceivePackagingStockTool::class,
        AdjustPackagingStockTool::class,
        // Suppliers & certificates
        ListSuppliersTool::class,
        GetSupplierTool::class,
        CreateSupplierTool::class,
        CreateCertificateTool::class,
        // Control bodies
        ListControlBodiesTool::class,
        CreateControlBodyTool::class,
        // Deliveries
        ListDeliveriesTool::class,
        GetDeliveryTool::class,
        CreateDeliveryTool::class,
        AddContainersToDeliveryTool::class,
        // Products, recipes, variants
        ListProductsTool::class,
        GetProductTool::class,
        CreateProductTool::class,
        SetProductRecipeTool::class,
        GetVariantTool::class,
        CreateVariantTool::class,
        VariantsToProduceTool::class,
        // Containers & traceability
        FindContainerByLotTool::class,
        FindContainersByItemTool::class,
        CloseContainersTool::class,
        AdjustContainerStockTool::class,
        RecordStockLossTool::class,
        TraceChargeTool::class,
        // Quality control
        ApproveDeliveryInspectionTool::class,
        BlockLotTool::class,
        ReleaseLotTool::class,
        // Production runs & batches
        ListProductionRunsTool::class,
        GetProductionRunTool::class,
        CreateProductionRunTool::class,
        UpdateProductionBatchTool::class,
        CompleteProductionBatchTool::class,
        UploadBatchOutputStockTool::class,
        // Documents
        RequestUploadUrlTool::class,
        // Cross-entity analysis
        GetOperationalStatusTool::class,
        StockOverviewTool::class,
        ListStockMovementsTool::class,
        GetMassBalanceTool::class,
    ];

    protected array $resources = [
        //
    ];

    protected array $prompts = [
        //
    ];
}
