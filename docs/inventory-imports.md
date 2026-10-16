# Inventory import plan

## Required shop format

From **Inventory → Import products**, download the product template. Keep its exact headings and add one product per row, removing the sample row. `sku`, `name`, and `price` are required; `category`, `opening_stock`, `low_stock_threshold`, and `uom` are optional. Optional columns may be blank or omitted; columns may be reordered. Cost and alternate-unit fields are excluded from this format. Upload CSV or XLSX with products on the first worksheet, review validation and counts, then explicitly confirm the duplicate-SKU strategy before any product changes. There is no column-mapping screen. Existing products keep their stock counts; opening stock is used only for newly created products.

`price` is the customer selling price. `opening_stock` is the starting quantity in the base unit (`uom`) for a new product. The current POS uses this unit and price. The unused alternate-unit columns (`alt_uom`, `alt_factor`, `alt_price`) were removed at the user's request. Template updates preserve any existing stored cost and alternate-unit metadata; no database fields were removed.

MAGJP uses a guided, tenant-scoped inventory import instead of attempting to execute arbitrary database exports. Multi-tenancy isolates shop data; it does not make unrelated source schemas compatible.

## Supported onboarding paths

- Shops without a previous system can enter products manually or complete the MAGJP CSV template.
- Spreadsheet-based shops must transfer their products into the template's fixed headings, then upload UTF-8 CSV or non-macro XLSX.
- SQL/TXT exports and custom column mappings are no longer accepted by the customer upload workflow.
- A database backup from any other vendor requires a separately verified adapter or an assisted migration. MAGJP never executes uploaded SQL.

Historical customers, sales, payments, repairs, users, and audit activity are not part of the inventory-import workflow. They require separate source-specific migration plans because their relationships and business rules differ.

October 10: the user chose product-only template onboarding for the pilot.
**Import history** was removed from the sidebar and its routes are disabled
by default. The [historical import implementation](historical-imports.md) and
internal legacy adapters remain for a separately reviewed assisted migration.
Product imports cannot backfill sales demand; forecasting must use sufficient
new recorded sales unless a historical migration is later agreed.

### Historical SQL upload compatibility gap

October 6 user clarification: the earlier website Import button accepted the
client's SQL export and supported a working historical-sales forecast. Git
history confirms that `601cea7` (May 10, 2026) called category, product, user and
sales imports; its `importSales` method parsed `sales` and `sales_items` into
Sale/SaleItem records. That parser was source-specific and skipped unmatched
or void sales, rather than importing arbitrary SQL. No repair-import handler
was found in that controller.

`ae29f12` (July 15, 2026, database-per-tenant foundation) replaced that handler
with a categories/products/opening-stock action. The later CSV/XLSX guided
wizard retained the narrower inventory scope. The commit history establishes
this loss of sales-import behavior but does not state why it was removed.
Do not describe historical SQL uploads as never having imported sales.

At the time of the investigation, formats remained CSV/XLSX with inventory field mapping, plus the
fixed CESSNET SQL/TXT adapter. "Universal" must not imply a generic database
or historical-sales importer. Supporting the user's intended SQL upload →
mapped historical sales → forecast workflow was a compatibility task;
it was not implemented or tested by that investigation. The October 7
implementation above restores the bounded workflow separately.
Preserve current tenant isolation, record relationships, source timestamps,
stock reconciliation and credential handling when defining that task.

## Workflow

1. A shop administrator uploads a supported file to generated private storage.
2. MAGJP verifies the extension, MIME type, signature, size, encoding, archive structure, and tenant context.
3. CSV/XLSX sources must use the template's exact canonical headings. Renamed, unknown, duplicated or blank headings are rejected; cost is not an accepted column. XLSX uses the first worksheet.
4. MAGJP parses the source into canonical staged data and produces counts and safe row-level errors without writing products.
5. The administrator reviews source rows, valid rows, existing SKUs, and new products.
6. The administrator chooses how existing SKUs behave: fail (default), skip, or update catalog details.
7. A confirmation is required. Small batches run inline; batches above the configured threshold use the encrypted tenant queue.
8. The result page and authenticated JSON endpoint expose only safe counts, state, and recovery guidance. The downloadable CSV report contains no source cell values, paths, or hashes.

Valid imported products may create their referenced categories during the atomic commit. This does not add manual category creation, editing, or deletion to the product interface.

Every import is stored in the resolved tenant database. Batch route binding, policy checks, role middleware, CSRF protection, and tenant-aware rate limiting apply to every operation.

## Duplicate and stock policy

- SKU comparison is trimmed and case-insensitive.
- `fail` writes nothing if any imported SKU already exists.
- `skip` ignores existing SKUs and creates only new products.
- `update` changes catalog fields for existing products.
- Existing stock is never overwritten by an import.
- Opening stock is applied only when a new product is created and creates an attributed stock-log entry.
- Confirmation and queue execution are idempotent by batch UUID.
- Confirmation freezes the selected strategy and records durable queued intent before dispatch. Delivery uses a leased, rotating token; `imports:dispatch-pending` runs every minute to recover interrupted queue handoffs and expired worker or validation leases without changing that confirmed strategy.
- Every source, including the fixed CESSNET adapter, requires a nonblank SKU. A legacy row without one is rejected before catalog writes.

## Source limits

Defaults are configured in `config/imports.php`:

- 10 MB per file
- 5,000 data rows
- 32 columns
- 32 XLSX worksheets
- no formulas, macros, encrypted workbooks, or external workbook references
- UTF-8 text sources only

## Retention

- An unconfirmed draft expires after 24 hours by default. Its private source and staged preview are removed when the retention command observes that expiry.
- Source and staged files for completed or failed imports are retained for 24 hours by default, then removed.
- Safe result-report files are retained for 30 days by default.
- The tenant-scoped batch row, adapter, hashes, terminal status, counters, timestamps, and safe report metadata remain as the audit record. File paths, original filenames, worksheet/mapping details, and inspection metadata are cleared when their private artifacts are purged.
- `imports:purge` runs daily through Laravel's scheduler. Retention values are configurable in `config/imports.php`.

## Adding another legacy adapter

A new adapter must have a documented source/version contract, fail-closed schema checks, canonical field mapping, representative sanitized fixtures, exact scope, and rollback/verification tests. It must parse data rather than execute source statements. Client exports and production customer data must never be committed to Git.

For a sanitized fixture, retain table/column names, file encoding, date/number formats, nulls, and representative edge cases while replacing customer names, phone numbers, emails, credentials, tokens, and payment data with synthetic values.
