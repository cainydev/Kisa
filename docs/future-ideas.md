# Future ideas

Backlog of larger features that are deliberately **not** built yet, so the app
stays lean. Each entry notes what already exists to build on.

## Premixes / intermediates

Produce a mix once and use it in several products later.

- `ItemType::Intermediate` already exists in the catalog enum.
- A posted batch would book a `ProductionReceipt` document into a new tracked
  container and lot of the intermediate item, next to its `ProductionIssue`.
- *Warenweg* then needs multi-stage lineage: final product → premix batch →
  supplier lots. The traceability graph builder walks batch allocations today;
  it would recurse through the intermediate's lot.

## Costing

- Purchase price per lot (on receipt, per base unit).
- Batch costing (*Herstellkosten*): raw materials from allocations × lot price,
  plus packaging from the pooled `ProductionIssue` lines.
- Scrap cost: losses (`StockDocumentType::Loss`) valued at the lot price.

## Weighing variance / *Schwund* analytics

- `batch_allocations` already keeps `planned_quantity` and `actual_quantity`.
- Report variance per material, product and operator over time, and flag
  recipes whose actual draw drifts from plan.

## Multiple storage locations / shelf bins

- `stock_locations` is a table, not an enum in the schema; `Warehouse` and
  `Quarantine` are the only internal locations today.
- Add internal locations (rooms, shelves) and a transfer action between them
  (`StockDocumentType::Transfer`); `StockQuery` already groups by location.
- The *Inventur* page could then count per location.
