# Current shop workflows

Updated 11 October 2026, Asia/Manila. These changes are available in the local review stack.

## Inventory and imports

Inventory filters as the manager types a SKU, name or category. Search covers the catalog across pages, keeps sorting and page size, and starts matching results at page one. Inventory, Sales, Quotations, Repairs, Customers and Staff lists use the common Newest, Oldest, Name A–Z and Name Z–A sorting choices where available.

Inventory → Import products provides a downloadable CSV template and a column guide. SKU, name and selling price are required; use one product per row, remove the sample row, and keep the exact headings. CSV and XLSX use **Upload → Review → Result**, with no column-mapping step. XLSX reads the first worksheet. Cost, alternate-unit columns, SQL/TXT uploads and normal historical sales/repair imports are excluded. Recent product import results remain on this page. Opening stock applies only to new products; existing stock, cost and alternate-unit metadata are preserved. See [inventory imports](inventory-imports.md) for the full review contract.

The inventory Delete action archives a product by setting it inactive. Completed sales, their item names, quantities and money remain. Even a database-level product deletion leaves the sale-item snapshot intact, with its product link null. Archiving prevents future checkout of the item. Products with tracked stock cannot be sold when stock is zero; this is enforced in the checkout interface and on the server. Untracked services remain sellable.

## Quotations and checkout

Enter a name for a returning customer, find items by name or SKU, and choose a fixed-amount or percentage discount. Discount and labor are separate groups; blank values mean zero. The selected discount type controls whether the entered value is currency or percent, and the displayed discount amount is always currency. Quotations can be filtered by pending, converted or expired status and sorted newest, oldest or by customer name. Conversion retains its saved customer name and discounted amount, and checks current price, identity and stock. New quotations and checkout are NON VAT; historical receipts are unchanged. See [calculation details](sales-tax-setting.md).

The quotation item input opens matching suggestions while you type. Each shows name, SKU, price and stock/service status. Click a choice or use Arrow keys and Enter; Escape closes the list. Changing the text clears the selected item until a new choice is made.

Customer order references use a readable format such as ORD-20261009-00001A. They are unique within the shop and are derived from immutable sale date/ID, without changing ledger rows. They appear in Sales, Warranty & RMA and confirmed offline receipts. Receipt lookup accepts the full order reference, old numeric receipt IDs and a saved offline operation UUID. Copied lowercase references work too. A device awaiting offline synchronization keeps its existing temporary operation UUID until the server confirms the order.

Cash checkout shows **Give customer** in large 32px type before saving and again after the durable save. The receipt preserves the customer's paid amount, cashier, and original purchase time. Warranty lookup shows that purchase time separately from the MTP save timestamp, so a later offline sync or import is not displayed as the purchase date.

A shared confirmation appears before finalizing a cash checkout or converting a quotation. Choose **Yes** to proceed or **No** to return; Escape acts as No. Returning preserves the entered details. Server-side validations still apply.

## Warranty and RMA

Warranty days are no longer entered or changed through the product form. Existing database warranty values remain unchanged. Claim eligibility requires the shop to acknowledge that it checked the applicable purchase and supplier warranty; the system does not automatically infer eligibility from a newly entered product value. A sale with unknown or unrecorded warranty remains unknown.

Open Warranty & RMA in the manager sidebar. Find the receipt by full order reference, legacy numeric receipt ID or saved offline UUID. Claims sit alongside order lookup on desktop; **View claims** jumps to the queue on mobile. The receipt shows the customer-paid amount, original purchase time, MTP save time and cashier. Review the item and purchase details, then acknowledge the warranty check before filing a claim. Claim lists support newest/oldest sorting and separate customer/manufacturer filters.

Only the shop admin can use Warranty & RMA; cashiers and technicians cannot
look up purchases or file claims there. For an old imported receipt, choose
**Original imported receipt**, select its import source and enter the exact
source receipt ID. This resolves the retained mapping to the existing purchase
without creating another sale.

Open **File a claim for this item** to capture the issue and optional claimant
name, phone/email, serial number and received condition/accessories. A serial
number covers one unit per claim. Record the proof and applicable terms checked
in the required verification notes and acknowledge the check. The claim keeps
the note, filing actor and check time separately from the original purchaser.
Validation retains the entered details and submission identity. Retrying the
same submission does not create another claim; changed details with that same
identity are rejected for review.

Customer outcome and manufacturer review are separate. The shop can replace or refund the customer now, reject the customer claim, or leave it open while waiting for manufacturer review. Manufacturer tracking follows **not sent → awaiting review → approved/rejected**. The shop records the actual submission and reference/notes; the application does not submit anything externally. The shop may act for the customer immediately or wait. Manufacturer updates do not move stock or repeat the customer outcome.

Refunds are capped at the discounted price paid for the claimed units. Replacement removes the claim quantity from the chosen active stocked product and writes a stock movement. Defective returns are not automatically sellable stock. Repeated resolution is refused; claims and original receipts remain as records. A confirmation with **Yes** and **No** appears before filing a claim, recording a customer outcome, or advancing manufacturer review. Escape acts as No, and returning preserves entered details.

After a replacement, **Record collection** confirms the customer has received
it and records the actor/time once. Collection does not deduct stock again or
record another refund. The action disappears after collection; repeating the
same request preserves the original handover record. Old claims show unrecorded
intake fields honestly. Purchases stored only in the separate archive tables
still have no claim path; repair jobs remain separate.

RMA outcomes are separate from the original sale. The Sales page shows recorded refunds and sales less refunds when a refund exists. Existing dashboard/forecast totals remain based on original gross sales; this workflow does not replace that reporting with net-return accounting.

The system does not guess an older sale's warranty from today's product settings or label it automatically eligible/expired. The shop verifies its applicable terms before claiming. Repairs remain a separate job workflow.

## Repairs

A new repair requires a customer name and at least one contact method: phone or email. Address is optional. An existing customer can be selected and reused. Manager assignment of a technician is optional. Repair lists can be sorted newest, oldest, customer name A–Z or Z–A, with status filtering.

Confirm before changing a repair to completed or released. **Yes** applies the transition; **No** or Escape returns to editing and preserves the entered details. The server still validates the transition.

## Customers, staff and settings

Customer and staff lists share the common Newest, Oldest, Name A–Z and Name Z–A sorting choices where available. Claims use chronological newest/oldest sorting and their own status filter.

The owner signs in by email. New or edited staff accounts require a username; staff email is optional. Legacy staff accounts without a username can continue signing in by email until the owner assigns a username. Once a username is assigned, that staff member signs in with the username instead of email. Password reset codes follow the existing email-code flow and are sent only to the owner email; account security settings link to those existing flows.

A confirmation appears before deleting records or deactivating staff. **Yes** proceeds; **No** or Escape returns without losing the current form details. Backend authorization and validation still apply.

Quotation printouts prominently show the shop name, address, phone and email. Settings include an optional, default-off “Prepared with MTP” footer, saved in tenant settings; it appears small in the print footer when enabled.

## Forecast and stock movement

Forecast product selection uses name/SKU search and independent 12-row pages when the forecast engine is enabled. Stock movement remains available while the engine is disabled, with All/Fast/Slow/Dead filters, search, 10/15/25/50 rows per page, and a mobile product list. Active products with tracked stock are classified using recorded quantities from the last 30 days: fast 50+, slow 1–49, dead no recorded sales. This label does not establish obsolescence or complete sales coverage. New customer receipts remain separate from imported historical source identities.

## Policies, sessions and offline checkout

Shop admin password recovery and staff resets use a six-digit email code sent only to the shop admin. Staff resets are separate from metadata editing. Local Gmail SMTP authentication has passed; actual OTP inbox receipt and hosted sender configuration still need acceptance. See [password codes](password-codes.md).

Tenant users review both full policies in a scrollable popup, check agreement, and continue. Super Admin is exempt. See [policy behavior](legal/publication-plan.md).

The current local session is stored in the database and expires after 120 minutes idle; browser close alone does not expire it. Offline checkout uses the previously configured device cache and has no separate coded 24-hour expiry. Saved sales remain local until replay succeeds. After session expiry, reconnect and sign in as the same tenant/user before syncing.

The login checkbox remembers the account for thirty days using an HttpOnly cookie. Reconnect now verifies the same shop/account and refreshes session/CSRF before uploading saved sales, including from the cached shell. If sign-in is required, the queue remains saved and resumes after that original account returns. One 419 permits one unchanged replay attempt; repeated authentication failure pauses. UUIDs and original checkout times are retained.

Open the POS online on each intended PC, phone or tablet before an outage and wait for its saved catalog/offline preparation. Checkout now works at phone widths. The same browser profile can reopen the prepared POS after shutdown and continue cash checkout from saved stock. Internet restores each device's own queue; Wi-Fi and mobile data work for the same online preparation/reconnection flow. Keep site data intact. Separate devices do not share live stock while disconnected, so stock/price conflicts remain saved for manager review. Device registration and the proposed A-to-B cashier handoff are outside the user's simplified scope. See [flow, verification and limits](offline-session-review.md).

The saved-sales section has one Export all saved sales button for a combined backup of the current device's queue. Each sale keeps its own original details, UUID and time in that file. Export leaves the queue intact; normal uploads remain automatic when the connection and original account are available.

Explicit logout is different: the logout guard blocks when any queued sales remain; successful logout invalidates the server session and clears that device's offline setup. Set up offline POS online again before the next disconnected shift. Do not clear browser data while sales are pending.

