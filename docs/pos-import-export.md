> Archived implementation record: the application additions described here were rolled back on October 9, 2026 to the Gelo-era application. This document is not the current feature contract. See docs/agent-handoff.md and the rollback evidence.

# POS import, archive and export contract

Updated October 9, 2026. See [reviewed quantity mappings and historical evaluation](reviewed-legacy-onboarding.md)
for the current operator workflow and verification. This document describes the additive POS workflow in
this checkout. It is a local implementation reference, not approval to load the
private Cess-Net backup into a client or hosted tenant. P0 remains open.

## What is implemented

The existing inventory import workflow remains the path for bulk inventory
onboarding. POS imports add four tenant-scoped kinds: `catalog`, `opening`,
`archive` and `customers`. Catalog, opening inventory and customer rows use a
fixed CSV/XLSX-to-record reader; historic sales use a fixed archive CSV or the
source-specific SQLite CLI. `HistoricalImportBatch` carries preview, actor,
source namespace, file and staged-payload hashes, expiry and reconciliation.
The confirmation action rechecks the actor, batch, payload, source keys and
current tenant state. A bounded commit is transactional; larger web batches
can use the configured tenant queue. Staged and original files use private
storage and the existing history purge lifecycle.

The archive is additive because current `sales` and `sale_items` represent
operational checkouts with stock and payment behavior. New tenant tables
`historical_sales` and `historical_sale_items` retain legacy snapshots without
calling checkout, creating payments, deducting stock, creating repairs or
notifying customers. `legacy_product_mappings` maps stable source product IDs
to current products. Sale and line identities are unique by stable
`source_system` plus source ID. An exact repeat is skipped; changed content for
the same key is a conflict. Original snapshots remain even when a product
cannot be mapped or a mapped product is later deleted.

Current implementations to follow are `app/Services/PosImports/`,
`app/Console/Commands/ImportCessnetSqlite.php`,
`app/Http/Controllers/Tenant/PosImportController.php`,
`app/Http/Controllers/Tenant/DataExportController.php`,
`app/Services/Forecasting/NormalizedDemandHistory.php` and the tenant
migration `2026_10_07_142747_create_pos_history_archive_tables.php`.

## Cess-Net source mapping and limitations

`CessnetSqliteReader` checks an exact allowlisted schema, reads with PDO SQLite
`mode=ro&immutable=1` and `PRAGMA query_only`, and verifies the SHA-256 again
after extraction. Numeric source values are selected as text and validated as
plain decimal strings; they are not first converted through PHP floats. The
source audit observed at most two decimal places, while archive storage accepts
up to four decimal places. This preserves the source's supplied decimal text.
The file limit is 100 MiB. The reader never runs SQL from the source file.

| Cess-Net source | Target and treatment |
| --- | --- |
| `products.id` | Kept as `source_product_id` in `legacy_product_mappings`; never treated as the destination product ID. The SQLite reader does not auto-link these IDs: run the catalog operation first to create explicit source-ID mappings. |
| `products.sku`, `name` | Candidate SKU and current product name. Catalog import is create-only; normalized SKU collisions/existing SKUs block it. Historical line snapshots retain their own SKU/name. |
| `products.category` | Category name resolves or creates a tenant category for a newly created product. Numeric source category IDs are not copied. |
| `products.uom` | Candidate current base unit. Blank units stay unresolved for demand eligibility. No conversion is inferred. |
| `products.cost`, `price`, `critical_stock` | Candidate current `cost`, selling `price`, low-stock threshold. Cost is not a verified valuation basis. Price semantics still need client confirmation. |
| `products.stock` | Candidate quantity for the separate dated opening operation only. It is never automatically loaded with archive/catalog work. Opening uses integer quantities and requires an empty, stock-tracked product with no stock log or sale line. |
| `products.alt_uom`, `alt_factor`, `alt_price` | Retained as source-line metadata for audit. No alternate-unit conversion or stock expansion is performed. |
| `sales.id`, `created_at` | Source sale identity and original timestamp; timestamp is interpreted using the explicitly supplied timezone and stored as UTC plus original timestamp text. |
| `sales.total` | Historical header `total`; subtotal, discounts, VAT, `paid`, `amount_paid`, change, seller and VAT flag are retained independently in `financials`. Their business meaning is not normalized by the importer. `vat_enabled` is not a void status. |
| `sales_items.id`, `sale_id` | Source line identity and parent sale. `sales_items` is the populated table. The separate `sale_items` table is empty and is not selected. |
| `sales_items.product_id`, `sku`, `name` | Source product identity and immutable line snapshot. A source product ID requires its catalog-created mapping. When source product ID is absent, exact SKU mapping is allowed only after a reviewer explicitly sets `sku_mapping_reviewed`; it defaults off. No fuzzy name match is used. |
| `sales_items.qty`, `uom` | Archived quantity and unit. The demand series includes a line only when it is mapped to an active stock-tracked product and its unit exactly matches that product's unit. Missing/mismatched units remain in the archive with a reason. |
| `sales_items.price`, `unit_price`, `line_total` | Kept as separate snapshot fields. The importer does not recalculate one from another or rewrite receipt totals. |
| `categories`, `uoms` | Schema-checked and counted as source metadata; names on product rows drive the current category/unit fields. No numeric foreign key transfer. |

The October 5 source audit found 351 products, 9,788 sale headers and 13,103
`sales_items` lines; the reader computes its counts from the selected file and
does not hardcode them. The audit counted 1,577 lines with a missing or
non-current source product identity, 12,900 lines with a blank/null unit, and
349 products with blank/null base UOM. It also found 12,695 lines where
`qty × price` differs from `line_total` and 333 where `qty × unit_price`
differs. These are retained as-is, with unresolved product/unit lines excluded
from current-product demand. Returns (3 rows), users/passwords/OTP/access,
stock logs, quotations, quote labor, customers, repairs and supplier data are
not migrated by this SQLite adapter. There are no source customer/supplier or
repair tables. No source stock log is replayed.

The SQLite adapter has no source sale-status field to distinguish voided or
cancelled receipts. It archives selected sales rows as source history; return
adjustments and status interpretation remain deferred pending client
semantics.

The user confirmed `Asia/Manila` as the source timezone. That resolves how to
interpret timezone-free timestamps; it does not establish completeness. The
last recorded sale is October 5, 2026 at 12:36:05 local time. That is not proof
of a full day or a final backup time. Keep the default `archive` analytics mode
until complete coverage is confirmed. Do not set `legacy_authoritative` or
`cutover` from the last sale timestamp alone. Parallel operation needs an
approved complete date range and a single authoritative source for each date;
cutover additionally needs the first native business date and an approved
fresh opening snapshot.

## Fixed upload contracts

Headers and order are exact. CSV is UTF-8, optional UTF-8 BOM, comma-delimited,
with standard double-quote escaping. Cells are limited to 4,096 characters;
formula-leading untrusted values are rejected. The shared web upload limit is
10 MiB, 2,000 records and 4,000 archive lines. Parsing enforces these limits
before building a staged payload. The local operator pipeline allows 15,000
headers and 25,000 lines. Full operator commits should use `--inline` and an
explicit 256 MiB PHP allowance instead of the 75-second web queue job. The archive
reader requires the exact namespace value in every row and a timestamp with
seconds, optionally `Z` or a numeric offset. If the timestamp has no offset,
the selected timezone is used; accepted web zones are `Asia/Manila` and `UTC`.

| Kind | Exact v1 header | Field behavior |
| --- | --- | --- |
| `catalog` | `sku,name,category,uom,cost_price,selling_price,critical_stock,tracks_stock` | SKU required, max 100 chars; name required, max 255; category max 255; UOM max 50; money is nonnegative with at most 2 decimal places and up to 8 integer digits; `critical_stock` is a nonnegative integer; `tracks_stock` accepts `true/false/1/0`. Blank cost and threshold default to zero. Existing normalized SKU rejects the row. New stock begins at zero. The SQLite adapter adds its source product ID through an internal field so a successful catalog commit creates the legacy source-ID mapping. |
| `opening` | `sku,quantity,uom,as_of_date` | Requires existing stock-tracked product, zero current balance, no stock log and no sale item; unit must match case-insensitively; quantity is a nonnegative integer; date is `YYYY-MM-DD`, valid and no later than today in Manila. Writes the balance once and one `opening_import` stock log. |
| `customers` | `source_id,name,email,contact_number` | Source ID and name required; source ID max 191, name/email/contact max 255; email validated when present. Uses existing customer model only. Same source key and same payload skips; changed payload conflicts. |
| `archive` | `source_system,source_sale_id,source_line_id,sold_at,sku,product_name,quantity,uom,unit_price,line_total,sale_total,currency` | One line per row; repeat header fields consistently for each receipt. Source sale and line IDs are strings; sale/line keys are stable within the namespace. The parser groups rows by sale. Decimal values are nonnegative plain numbers up to 10 integer digits and 4 fractional digits; omitted optional amounts stay null. Header total is stored once. |

Published examples are [catalog-v1.csv](import-templates/catalog-v1.csv),
[opening-v1.csv](import-templates/opening-v1.csv),
[customers-v1.csv](import-templates/customers-v1.csv), and
[archive-v1.csv](import-templates/archive-v1.csv). The application serves
these from `resources/import-templates/`, so they remain available in Docker
images that omit the repository `docs/` tree. XLSX is accepted through the
existing safe XLSX preflight and is converted to the same exact header/row
contract; it is not a distinct workbook schema. Macro-enabled files, formulas,
external references, encrypted files, unsafe archive paths and oversized
workbooks are rejected by the shared reader. CSV templates are the reliable
documented interchange format.

The web archive upload has a separate reviewer option,
`sku_mapping_reviewed` (default `false`). It authorizes exact SKU matching only
for lines whose source product ID is absent. It cannot repair lines whose
source product ID is present but missing from the source catalog, and it does
not modify already archived rows. Reviewed quantity revisions now resolve
already archived rows during extraction and export through
`ReviewedQuantityResolver`; original snapshots and financial amounts remain
immutable. The [mapping guide](reviewed-legacy-onboarding.md) defines the separate
approval, date-range, conversion and provenance contract.

Archive IDs and numeric decimals are not inferred from filenames. Use a stable
namespace for every overlapping backup from the same POS dataset. File hash
and source keys serve different purposes. Store spreadsheet identity columns
as text; leading zeros already removed by a spreadsheet cannot be recovered.
File hash
alone does not detect overlapping ranges. A repeated header whose details
disagree is invalid; a complete receipt's header/line total difference is
reported as a warning, not silently recalculated. Archived money uses four
decimal places in tenant storage so the archive can preserve supplied values.

## Local Cess-Net CLI

Run only against the local browser/test stack through the repository wrapper.
The command refuses production environments, requires exactly one of
`--dry-run` or `--commit`, resolves an exact registered active tenant, verifies
that the initialized tenant connection matches its expected database, and
always ends tenancy in `finally`. Commit requires an active tenant Shop Admin
ID. `--inline` with `--commit` performs the same transactional commit in the
operator process and restores the queue threshold afterward. It does not fit
models. CLI private source storage contains a source digest/count manifest;
the staged payload contains only allowlisted business snapshots, never the
whole SQLite database or its credential tables. `--file` is a path visible inside the Sail app container. For a private
local copy stored at the repository path shown below, the container path is
`/var/www/html/docs/import export plan/Cess-Net-Backup-POS-Oct05.sqlite`.

Dry-run archive extraction (example tenant ID is a placeholder; substitute an
existing registered local synthetic tenant):

```bash
bash scripts/merge-sail.sh artisan data:import-cessnet \
  --tenant=existing-synthetic-tenant \
  --file='/var/www/html/docs/import export plan/Cess-Net-Backup-POS-Oct05.sqlite' \
  --source=cessnet-main \
  --timezone=Asia/Manila \
  --operation=archive \
  --analytics-mode=archive \
  --dry-run
```

Catalog preview/commit is a distinct operation. It creates only products that
do not already exist by normalized SKU and records explicit source product
mapping when the source ID is supplied. It does not initialize stock:

```bash
bash scripts/merge-sail.sh artisan data:import-cessnet \
  --tenant=existing-synthetic-tenant \
  --file='/var/www/html/docs/import export plan/Cess-Net-Backup-POS-Oct05.sqlite' \
  --source=cessnet-main --timezone=Asia/Manila --operation=catalog \
  --analytics-mode=archive --dry-run
```

Only run opening inventory as a separate reviewed operation after confirming
that the source stock is an accepted snapshot, the destination products have
no native activity, and the date is the actual snapshot date. It overwrites
zero to the selected quantity once, with a dated log; this is not a
reconciliation operation:

```bash
bash scripts/merge-sail.sh artisan data:import-cessnet \
  --tenant=existing-synthetic-tenant \
  --file='/var/www/html/docs/import export plan/Cess-Net-Backup-POS-Oct05.sqlite' \
  --source=cessnet-main --timezone=Asia/Manila --operation=opening \
  --as-of=YYYY-MM-DD --analytics-mode=archive --dry-run
```

After reviewing a successful preview, replace `--dry-run` with `--commit` and
provide `--actor=ACTIVE_SHOP_ADMIN_ID`. The command prints safe counts and a
batch ID. For operational cutover, first approve complete coverage and native
start and then use `--analytics-mode=cutover --coverage-start=YYYY-MM-DD
--coverage-end=YYYY-MM-DD --native-start=YYYY-MM-DD`; do not use these flags
while coverage is unknown. `legacy_authoritative` uses the same coverage
start/end without `native-start`. A fresh opening snapshot must be obtained
separately for real operational cutover. These are examples only; no command,
preview, commit, or client import was run for this documentation change.

## Demand history and coverage

`NormalizedDemandHistory` supplies the existing quantity-forecast contract.
It joins native completed-sale line quantities with eligible legacy lines for
the authorized source and coverage dates. The timezone is `Asia/Manila`.
Dates outside approved complete legacy coverage are not padded with zeroes;
within an explicitly covered period an absent sale date is a covered zero.
On cutover dates at/after `native_start`, native sales take authority. The
native source is excluded from the legacy side to avoid counting both copies.
The tenant's native analytics mode defaults to `operational`. In `pilot` mode,
native sales quantities are excluded from forecasting and any native-authority
days are removed from covered zero-fill; eligible legacy history still follows
its approved coverage rules. The mode is included in the authority/cache hash.
Changing it affects demand analytics only; it does not change recorded sales or
stock. Returns are not netted, and imported history does not become a native
sale.

Demand is unavailable for inactive/service products, unresolved product links,
missing or mismatched units, invalid quantities, insufficient coverage/history,
or sparse series. Eligibility requires at least 56 days and 14 positive days,
with the operational series reaching yesterday in Manila. Historical evaluation
uses its explicit completed cutoff and withheld future dates instead. Conversions
apply only through approved quantity reviews, never from an unreviewed alternate
factor or global default unit. Imported snapshots remain archived even when excluded from a
forecast. This integration feeds the existing forecasting boundary; it does
not make a financial revenue target equivalent to product demand.

For Cess-Net, keep `analytics-mode=archive` until a reviewer has approved the
complete source range. The known extract ends mid-day on October 5, so current
evidence cannot certify October 5 coverage or support a cutover date. An
archive-only commit will retain audit history without making it authoritative
for demand.

Use the local/browser-only command to choose whether native demonstration or
parallel-pilot sales contribute to demand analytics. It resolves an exact
registered tenant and changes the central tenant setting; it does not rewrite
sales or inventory:

```bash
bash scripts/merge-sail.sh artisan data:set-native-analytics-mode \
  existing-synthetic-tenant pilot
```

Use `operational` to include native quantities again. The command rejects
environments outside local, testing or browser.

## Exports

The tenant export controller streams UTF-8 CSV with `private, no-store`,
`nosniff`, report generation time and `Asia/Manila` timezone metadata. Date
filters on dated exports are inclusive business dates (`from`, `to`).
Untrusted text beginning with spreadsheet formula characters is prefixed with
an apostrophe. These reports are data extracts, not complete backups and not
all are re-importable templates.

| Kind | CSV header |
| --- | --- |
| `catalog` | `source,generated_at,timezone,sku,name,category,base_unit,cost_price,selling_price,critical_stock,tracks_stock,is_active` |
| `inventory` | `source,generated_at,timezone,sku,name,quantity,base_unit,tracks_stock` |
| `native-sales` | `source,generated_at,timezone,sale_id,occurred_at,subtotal,discount_amount,vat_amount,total_amount,payment_method,currency,labor_amount,amount_paid,change_amount,row_type,line_id,product_id,product_name,quantity,uom,unit_price,line_total` |
| `legacy-sales` | `source,generated_at,timezone,source_system,source_sale_id,source_line_id,sold_at,original_timestamp,sku,product_name,quantity,uom,unit_price,line_total,sale_total,currency,mapping_status,eligibility_reason,row_type,source_product_id,price,financials_json,line_metadata_json,analytics_mode,coverage_start,coverage_end,native_start,financial_status,normalized_product_id,normalized_quantity,normalized_uom,normalization_reason,quantity_resolution_reason,review_id,review_revision` |
| `repairs` | `source,generated_at,timezone,repair_id,created_at,completed_at,device,issue_description,status,estimated_cost,final_cost` |
| `forecast` | `source,generated_at,timezone,sku,product_name,uom,forecast_date,model,predicted_quantity,lower_bound,upper_bound,training_cutoff,history_start,model_version,approved_coverage_days,authority_sources,mode,withheld_actual,external_mae_units_per_day` |

Exports use existing model/report permissions: product view for catalog and
inventory, sale view for native sales, repair view for repairs, and Shop Admin
for legacy archive and forecast. Cashiers see their own native sales;
technicians see their own repairs. Forecast export requires an eligible
product and a completed forecast result. Native sales exports have one `header`
row per receipt and one `line` row per item; `source` is `native` or
`native_pilot` according to the tenant analytics mode. Line rows include the
current product ID and item name snapshot, not a SKU (native sale items do not
store one). Legacy exports also use separate header/line rows: totals and
financial JSON appear on headers; source product ID, original `price`, and
line metadata appear on lines. Coverage mode and date fields are repeated for
both row types. These report CSVs are not direct round-trip imports. No
financial amounts are invented. `financial_status` distinguishes
`financial_snapshot`, `partial_financial_snapshot` and `demand_only` according
to the original total/unit-price/line-total fields present. None of these
labels certifies complete accounting or validates unreviewed price semantics.
When every amount is missing, preview aggregates display Unknown rather than zero.
No
passwords, OTPs or credentials are included. `catalog` export carries extra
reporting columns and `inventory` is a point-in-time snapshot; neither matches
an import header and the inventory snapshot is not a stock-reset input. The
archive-v1 import is the published archive format. XLSX exports are not implemented.
Selected inventory/native/archive receipt HTML print reports now reuse browser
Print / Save as PDF; there is no server PDF engine. See the updated mapping guide.

## Private source and cleanup

Keep the SQLite backup and derived client rows in private ignored storage.
Never copy the source file, raw rows, names, credentials or account data into
public documentation, committed templates, screenshots or synthetic demos.
The import's source and staged payload are stored under private application
storage with digest verification. Drafts expire after 24 hours; source/stage
files for completed or failed batches are eligible for the existing daily
`history-imports:purge` cleanup after 24 hours. Purge removes files while
retaining batch/audit metadata and imported history. A deletion failure stays
eligible for retry. The SQLite input supplied to the CLI is read-only and is
not modified or copied into tenant business tables as a database.

For a reviewed full local archive, the implemented synchronous command is:

```bash
bash scripts/merge-sail.sh php -d memory_limit=256M artisan data:import-cessnet \
  --tenant=existing-synthetic-tenant \
  --file='/var/www/html/docs/import export plan/Cess-Net-Backup-POS-Oct05.sqlite' \
  --source=cessnet-main --timezone=Asia/Manila --operation=archive \
  --analytics-mode=archive --commit --inline --actor=active-shop-admin-id
```

Identifiers are placeholders. This command was tested with synthetic SQLite
fixtures; the actual client backup was only read/previewed. It is not approval
to copy client rows into a review fixture. Obtain approved identity/unit
mappings and complete coverage before selecting forecast authority.

## Verification status

The local source preflight was read-only and reported 9,788 sale headers and
13,103 lines with the source hash unchanged. A read-only normalization profile
reported a 96 MiB limit, peak memory 92,274,688 bytes (88 MiB), and 0.682
seconds elapsed; this is a parser profile, not a production capacity claim.
Core verification passed 37 tests / 240 assertions, including actual-source
read-only preflight and a 10,000-header/10,000-line synthetic archive. The
2,000-header/4,000-line synthetic check also passed at a 96 MiB PHP limit.
The additive schema is applied and attested to the three existing local
rehearsal tenants after a private backup; all 13 original business/account
table hashes per tenant matched afterward. No real client records were
committed or trained. See [exact commands and evidence](audits/2026-10-07-pos-import-export/README.md).
The source timezone is user-confirmed; full-day coverage, unit
behavior, source price/cost semantics, return treatment and acceptance of the
source stock snapshot remain unresolved business facts. Intraday cutover and
financial correction require a separate reviewed workflow. Quantity reassociation
is now supported without changing raw archive rows; the implemented authority
boundary is a Philippine business date. The October 9 mapping migration is
prepared/tested only; existing tenant rollout was not performed in this refinement.
