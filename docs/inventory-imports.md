# Inventory import plan

MAGJP uses a guided, tenant-scoped inventory import instead of attempting to execute arbitrary database exports. Multi-tenancy isolates shop data; it does not make unrelated source schemas compatible.

## Supported onboarding paths

- Shops without a previous system can enter products manually or complete the MAGJP CSV template.
- Spreadsheet-based shops can upload UTF-8 CSV or non-macro XLSX files, choose a worksheet, and map their headings to MAGJP fields.
- The pilot CESSNET shop can upload the verified legacy SQLite SQL/TXT export. Its fixed adapter reads only categories, products, and opening stock.
- A database backup from any other vendor requires a separately verified adapter or an assisted migration. MAGJP never executes uploaded SQL.

Historical customers, sales, payments, repairs, users, and audit activity are not part of the inventory-import workflow. They require separate source-specific migration plans because their relationships and business rules differ.

## Workflow

1. A shop administrator uploads a supported file to generated private storage.
2. MAGJP verifies the extension, MIME type, signature, size, encoding, archive structure, and tenant context.
3. CSV/XLSX sources show a server-validated column-mapping step. CESSNET uses a read-only fixed mapping.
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
