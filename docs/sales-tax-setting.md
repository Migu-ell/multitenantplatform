# Quotations and NON VAT checkout

Updated 9 October 2026, Asia/Manila.

New sales and quotations add no VAT. The checkout and quotation forms have no tax control or tax line. Existing completed receipts keep their recorded amounts. Stored tenant tax settings and the old operator command no longer affect new checkout calculations.

Both forms support a fixed peso discount or a percentage from 0 to 100, with up to two decimal places. Discounts apply to the item subtotal; quotation labor is added afterward. The resulting peso discount is saved with the transaction. A quotation also records the selected discount type.

Enter a purchaser name at checkout or a customer name on a quotation. Blank checkout names are recorded as Walk-in. Quotation conversion carries the saved name into the sale. Search quotations by customer name and optional Manila date range; search its item choices by SKU or name.

Offline operations already accepted by the server replay their original receipt unchanged. Unaccepted operations or old taxed quotations that no longer match the current rules require reconciliation or a new quotation. New checkout stays NON VAT even if an older cached catalog contains a tax rate.

See [shop workflows](shop-workflows.md) for warranty processing and [offline recovery](offline-pos-recovery.md) for pending-sale recovery. This document describes application calculations; it does not determine a shop's tax registration or filing obligations.
