# Proposed invoice, warranty and printing-service scope

Discussion recorded 2026-10-03, Asia/Manila. The user reports that the shop
provides printing services and may already use handwritten paper invoices.
The physical form, registration status, VAT status and accepted workflow have
not been verified. This is a recommendation for clarification, not a confirmed
business decision or authorization to implement fiscal printing.

October 4 clarification: the user has observed large placeholder stock numbers
for print services and fixed-size/priced tarpaulin entries. The [inventory research](README.md#retired-planning-and-review-copies)
records source aggregates and a recommended explicit untracked-service model.
This is separate from whether the application prints customer documents.

## Recommendation

If the shop already issues valid registered manual invoices, keep that process
for the pilot and make application printing optional. Do not build a replacement
invoice/PDF engine merely to complete a feature checklist. An authorized sale
detail page and a way to associate the issued manual invoice reference with
the recorded transaction may provide more immediate value. Design that link
around the actual workflow, including any consolidated invoice; do not assume
every small transaction has its own paper number.

For warranted parts, first ask whether the existing invoice plus recorded
warranty terms already provides adequate proof. If an extra document is useful,
add a small Warranty Slip print view referencing the sale and manual invoice,
with the item/serial (where required), original purchase date, agreed terms
and warranty period. Browser Print/Save as PDF is enough for this bounded use.
It must not be represented as a replacement tax invoice. Its wording and
registration treatment need confirmation before live customer use; a disclaimer
alone is not an exemption.

For printing/photocopy/scanning services, the app need not automatically print
another document if the accepted manual-invoice workflow covers the sale.
Record the service, quantity, price and payment correctly regardless. Do not
confuse selling a printing service with the POS printing a sales document.

## Official guidance checked

BIR's [RMC 77-2024 digest](https://bir-cdn.bir.gov.ph/BIR/pdf/RMC%20No.%2077-2024%20Digest.pdf)
treats invoices as evidence of goods and services. VAT sellers issue them for
every sale; non-VAT sellers generally issue at PHP 500 or more, on buyer request
regardless of amount, and for qualifying daily aggregates of smaller sales.
Thus printing services do not have a blanket no-invoice exception. The shop's
actual registration and document must be confirmed with its accountant/RDO.

BIR's [RMO 24-2023 digest](https://bir-cdn.bir.gov.ph/local/pdf/RMO%20No.%2024-2023%20Digest%20FINAL.pdf)
distinguishes accreditation from registration. It includes internal/supplementary
special-purpose systems that are not subject to accreditation but still require
registration/PTU. Keeping manual invoices or disabling app printing does not
by itself establish this application's regulatory classification. Confirm its
intended live use; this review does not certify the system or shop.

## What the SQL and implementation establish

Read-only inspection used the existing literal parser; source SQL was not
executed or imported. Names in the old catalog and historical sale lines show
printing, photocopy, scanning and lamination activity. Those are heuristic
classifications, not an approved service mapping. Category-only classification
can mix service work with supplies and hardware.

The old business-table schemas contain no dedicated warranty, serial-number,
invoice or service-type fields. Their absence does not prove the shop has no
paper warranty/invoice records. The separate `returns.reference_no` field does
not establish an invoice register. Zero VAT values do not establish VAT status.

The current `Product` model has no service/stock-tracking distinction.
`RecordSaleAction` checks and decrements stock for every cart item; the offline
catalog also reserves every quantity. Confirm whether a printing quantity means
billable pages, physical sheets, or a service count. If services must be sold
without finite product stock, define an explicit service/non-stock flag across
catalog, online/offline validation, sale snapshots and reporting. Track paper
or ink separately only to the level the shop actually needs. Do not invent a
large fake stock balance to bypass validation. This is a P0 requirement if those
services are in the live pilot; otherwise leave them explicitly out of scope.

## Relationship to remaining audit work

- F5: enforce cash-only in frontend/backend for the pilot, or repair noncash
  expected-total and actual-tender handling before offering it.
- F6: preserve or validate the sold item identity/unit across delayed sync.
  This matters to history and service units even if printing is deferred.
- F7: make forecasting disabled by default; the current explicit local false
  setting is not enough for every deployment.
- F8: reject central-only queue connections for tenant imports. F4's actual
  confirmer identity remains a separate required import fix.

None of F4–F8 was implemented during this scope discussion. Suggested order:
small configuration guards, the enabled-payment decision, sale snapshot/service
mapping, then import authorization before real imports. Continue actual-PC,
source, recovery and manager acceptance in parallel. Printing stays optional
until the workflow establishes a need.
