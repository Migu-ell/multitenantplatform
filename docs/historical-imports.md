# Historical sales and repair imports

Implemented October 7, 2026; deferred from normal shop use October 10 at the
user's request. **Import history** is absent from the sidebar and its routes
return 404 while `imports.history.enabled` is false (the default). The
implementation below is retained for a separately reviewed assisted migration;
it is not part of the current product-template workflow.

This workflow is separate from inventory onboarding. Both use the signed-in shop's database;
multi-tenancy does not make different vendors' database schemas interchangeable.

## Formats and scope

| Source | Supported history |
| --- | --- |
| UTF-8 CSV or non-macro XLSX | Sales with column mapping; separate files for repairs |
| Supported CESSNET SQLite SQL/TXT export | Fixed sales/line mapping, optional verified quotation labor and missing catalog |
| Binary `.sqlite`, arbitrary SQL or another POS backup | Not accepted; needs a reviewed export or its own verified adapter |

Sales CSV/XLSX contains one row per sale line. Repeat the same sale header for
all its lines. Required fields are `source_id`, `sold_at`, `sku`, `quantity`,
`unit_price`, `total` and `paid`. Optional fields include `line_id`,
`line_total`, `subtotal`, `discount`, `tax`, `labor`, `change`,
`payment_method`, `product_name`, `uom` and `cashier_name`. Download the sales
template in the application. Dates use `YYYY-MM-DD HH:mm:ss` and the selected
Asia/Manila or UTC time zone. Quantities must be positive whole numbers; money
must be nonnegative decimal amounts with at most two decimal places. Sale
totals, line arithmetic and tender/change must reconcile. A transaction-total
CSV without product quantities cannot supply product-demand forecasting.

Repairs use `source_id`, `device`, `technician_email`, `status` and `created_at`;
optional fields are `issue_description`, `estimated_cost`, `final_cost`,
`completed_at`, `technician_notes` and `customer_email`. Status is `pending`,
`in_progress`, `completed` or `released`. Technician email must resolve to an
existing active technician in this shop. A supplied customer email must resolve
to exactly one existing customer. Imports do not create identities or repair
parts, charges, stock movements or warranty relationships.

## Review and commit

1. Upload privately, choose the type and time zone, and keep the same source
   label for later exports from that system.
2. Map spreadsheet headings. An explicit **Not included** choice excludes that
   field even if the file has a same-named column. SQL/TXT uses fixed mapping.
3. Review record/line counts, dates, product matches and safe errors. Any issue
   blocks confirmation; no business records have been written yet.
4. Confirm the issued preview version and token. Up to 200 records commit
   inline; larger batches use the encrypted tenant queue.
5. Review the completed counts. Exact previously imported records are skipped.
   Changed data with the same source label/type/source ID is a conflict, not an
   update. Changing the source label deliberately creates a different identity
   namespace and can duplicate business history.

The commit rechecks current administrator authority, files, references and
source identities under tenant locks and a database transaction. A failing
batch rolls back its business writes. Source timestamps become UTC
`occurred_at`; sales `created_at` records receipt by this system. Existing sales
reports and forecasting use occurrence time. The importer is attributed to the
confirming administrator; the old cashier name is separate origin metadata.
Historical sales do not call checkout or deduct current stock again.

CESSNET may add only missing catalog products when explicitly selected.
Existing catalog/stock stays unchanged. A new product's opening stock gets an
attributed stock log. This optional catalog copy is not a stock reconciliation
or permission to use an unreviewed client balance.

## CESSNET contract and client limitations

The required fixed schemas are `categories` (2 columns), `products` (13),
`sales` (14), and `sales_items` (10), matching the audited export. The optional
`quotations` schema has 14 verified columns. Only its ID, sale link and labor
are retained for reconciliation. A linked quotation must identify one valid
sale; duplicate links, invalid labor and mismatched totals are errors. The
adapter uses `paid` as tender, not the source's all-zero `amount_paid`, and does
not mistake `vat_enabled` for a void flag. Source users/passwords, customer
records and unrelated tables are not imported. It does not create quotations.

The October 5 client backup was checked read-only and remains unchanged. Its
9,788 sales and 13,103 lines exceed one batch. The existing
[SQLite audit](pilot-sqlite-audit-2026-10-05.md) still has unresolved product,
unit/price, negative-discount, return and stock mappings. Strict validation
will reject those inconsistencies; no source rows are silently dropped or
assigned by product name. Use complete sale groups when making reviewed
smaller exports, including their lines and linked quotation rows. No real
client import or forecast training was authorized or performed in this work.

## Upload protections and limits

Files are treated as untrusted data. SQL statements are never executed;
allowlisted literal parsing feeds parameterized ORM writes. Extension, MIME,
signature, UTF-8, private path containment and size are checked. CSV rejects
formula prefixes. XLSX preflight rejects macros, formulas, external references,
unsafe archive paths, encrypted files and excessive expansion/cell counts.
Server-generated paths, file hashes, administrator policy, tenant-bound routes,
CSRF and upload throttles protect the workflow. Source values, passwords and
paths do not appear in error reports. No antivirus scanner is configured;
these controls do not certify a file as virus-free. See
[OWASP upload guidance](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html).

History limits in `config/imports.php` are 10 MiB uploaded, 10,000 supported
source rows, 5,000 records, 32 columns and 4,096 characters per cell. SQL counts
rows across its supported tables. XLSX additionally allows at most 16,000
declared row-by-column cells and 8 MiB expanded archive data. A wide XLSX can
reach its cell limit before its row limit; use CSV or smaller exports. Ordinary
inventory retains its separate pilot limits.

Drafts expire after 24 hours. Completed/failed source and stage files are
eligible for removal after 24 hours, observed by daily `history-imports:purge`.
Failed deletion retains paths for retry. Durable batch/origin audit metadata
and imported business records remain. `history-imports:dispatch-pending` runs
each minute to retry interrupted queue delivery; it does not invent a new
confirmation. Deploy the additive tenant migration and keep the tenant worker
and scheduler running. See [verification evidence](audits/2026-10-07-history-imports/README.md).
