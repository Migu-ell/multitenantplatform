# Offline POS stock and recovery fixes (F1–F3)

Implemented and verified 2026-10-03, Asia/Manila, in the existing `prev-ui`
release worktree. Changes are uncommitted. The [audit](README.md#retired-planning-and-review-copies)
records the original failures; this note records the resulting behavior.

## What changed and why

| Finding | Implemented behavior | Reason |
| --- | --- | --- |
| F1: two tabs sell the last unit | One IndexedDB transaction checks the shared owner, saved catalog, prices/tax and all outstanding reservations before adding the new sale. The losing cart is retained and shows a stock message. | A cashier can hand over goods immediately after local confirmation. Server rejection after reconnect is too late to prevent that physical oversell. |
| F2: accepted sale can be removed | Queue removal is unavailable and the storage API refuses deletion of saved cash sales. The server receipt is retained until a fresh catalog and release of the specific accepted reservations commit together. | Accepted and uncertain sales must not release stale stock or lose their only local record. |
| F3: review/blocked sale cannot recover | The first affected entry offers **Check and retry** and full saved details. The queue footer and offline-shell section header offer one JSON backup of all locally saved sales; each sale remains a separate unchanged record in the backup. Retry retains the original operation ID, checkout time, quantities, prices, discount and tax; later sales resume after it succeeds. | Recovery must neither silently alter a sale nor create a second server sale. |

Catalog refresh and sync share one browser Web Lock across tabs. Each refresh
captures the accepted IDs before its request and checks the saved catalog's
revision before applying the result. Applying the catalog and releasing those
reservations is atomic. Network requests have a 15-second bound; a timeout
retains the original sale for replay. The server's existing operation-ID lookup
can recover a response lost after acceptance without creating another sale.

Local notifications refresh stock/outbox displays in other tabs. They are not
the correctness boundary: the storage transaction still rejects a conflicting
save when a notification has not arrived. Notification failure cannot turn a
committed cash sale into a reported failed save.

The offline shell shows saved details and exports one combined backup of all
locally saved sales while disconnected. Each sale remains an individual
unchanged operation in the backup. Actual
retry requires opening the authenticated online POS, which obtains a fresh
session/CSRF token. Older queue records remain readable; their missing product
labels use a product-ID fallback. New local labels do not change the server
request or its idempotency hash. The database version is unchanged.

## Is this overengineering?

These are standard POS correctness safeguards. Atomic writes protect the last
unit; immutable operation IDs protect cash totals; retained receipts and
explicit retry protect reconciliation. The implementation uses the existing
Laravel/Blade/PWA stack and a small storage transaction helper. It adds no
backend endpoint, database migration, dependency, worker, or generic sync engine.

The shared lock deliberately covers catalog refresh as well as POST replay.
Locking only the POST would still allow an older catalog response to overwrite
stock after acceptance. IndexedDB transactions protect local data; Web Locks
coordinate the asynchronous network sequence. Their separate roles are described
in [MDN IndexedDB transactions](https://developer.mozilla.org/en-US/docs/Web/API/IndexedDB_API/Using_IndexedDB#adding_retrieving_and_removing_data)
and [MDN Web Locks](https://developer.mozilla.org/en-US/docs/Web/API/Web_Locks_API).

## Operator recovery and limits

1. Open the queue and inspect **Saved sale details**. Check its operation ID,
   original checkout time, line quantities/prices, discount/tax, total and cash.
2. Correct the reported cause through the authorized workflow. For example,
   restore the account permission or correct an erroneous stock/price setting.
   Do not change valid current business data merely to make an old sale pass.
3. Choose **Check and retry** on the first affected sale. The server checks
   whether that original operation was already accepted, then evaluates the
   unchanged sale if it was not. Repeated unresolved errors remain visible.
4. If the original sale cannot be accepted, use **Export all saved sales** and
   retain the queue for manager reconciliation. The dated JSON file is a backup
   containing each locally saved sale as a separate unchanged operation. Export
   is a copy, not a server import, confirmation, or resolution. Later sales
   remain blocked while that first sale is unresolved.

Automatic repricing, refunds, voids and linked corrections are not implemented
by this change. They need agreed business rules and a separate authorized,
auditable workflow. A cashier cannot erase a saved sale to unblock logout.
This limitation must be included in manager acceptance; F3 now supports safe
unchanged retry and evidence recovery, not every possible accounting correction.

Use the supported desktop browser on the existing secure site/profile.
Catalog/sync operations fail closed when Web Locks are unavailable; saved local
sales remain intact. Keep other tabs updated when loading this code. An already
open tab running old assets still runs the earlier behavior until reloaded.
No setup or update should clear site data with an unresolved queue.

## Verification

| Check | Result and scope |
| --- | --- |
| Dedicated Playwright recovery gate | **11 passed** in 25.9 seconds. Rendered POS, real IndexedDB, intercepted catalog/sale HTTP. Includes direct simultaneous storage writes, stale price/tax, sequential/simultaneous tabs, accepted retention/reload/deletion guard, lost response, delayed catalog vs sync, review/permission recovery, exact JSON export and built offline shell. |
| Server sale/time tests | **15 passed, 221 assertions** in 77.49 seconds. Existing replay, transaction, conflict, tenant/role and occurrence-time contracts on separate `testing`/`testing_` databases. |
| Final offline-shell label adjustment | **1 targeted case passed** in 5.7 seconds after changing the saved count to include review entries. This repeats one of the 11 cases; it is not an extra distinct case. |
| Frontend build and Blade view compilation | Passed. |
| Review, patch and artifacts | Independent read-only review found no material application defect; patch whitespace passed. Screenshots were inspected. |
| Rehearsal preservation | Before/after: 4 products, 17 sales, 18 stock logs, identical product/sale state hashes; ML remains disabled. See the manifest. |

The browser tests intercept sale writes before navigation, cover all tabs, and
block other non-GET/HEAD requests within test contexts. Global setup signs in
to the synthetic app; it does not prepare fixtures. The built shell is opened
directly then taken offline. This verifies its recovery UI, not a fresh
service-worker fallback or physical device restart. Browser HTTP simulations
and separate PHP tests are complementary; they are not a newly witnessed
end-to-end production reconnect trial.

The legacy browser logout case now expects sync/catalog reconciliation before
cleanup instead of removing its saved sale. It was syntax checked but the
stateful full browser gate was not rerun on the preserved manual rehearsal.

### Commands

Run in the release checkout. Build before running the browser gate:

```bash
bash scripts/merge-sail.sh npm run build
bash scripts/merge-sail.sh artisan view:cache
bash scripts/merge-sail.sh exec -T -u sail laravel.test env \
  BROWSER_BASE_URL=http://localhost BROWSER_TENANT_URL=http://browser-e2e.localhost \
  BROWSER_DOCKER_HOST_RULES=false \
  npx playwright test --config=playwright.recovery.config.js

bash scripts/merge-sail.sh exec -T laravel.test env \
  APP_ENV=testing SESSION_DRIVER=array SESSION_CONNECTION=central \
  CACHE_STORE=array QUEUE_CONNECTION=sync TENANCY_DATABASE_PREFIX=testing_ \
  DB_DATABASE=testing CENTRAL_DB_DATABASE=testing LEGACY_COPY_SOURCE_DB_DATABASE=testing \
  ./vendor/bin/pest tests/Feature/Tenancy/OfflineSaleSyncTest.php \
  tests/Feature/Tenancy/OfflineSaleTimestampTest.php --colors=never
```

### Retained evidence

- [Browser results](audits/2026-10-03/f1-f3/browser-tests.txt),
  [server results](audits/2026-10-03/f1-f3/server-tests.txt),
  [final shell check](audits/2026-10-03/f1-f3/offline-shell-final.txt), and
  [source/artifact hashes and rehearsal counts](audits/2026-10-03/f1-f3/verification.json).
- Screenshots: [last-unit rejection](audits/2026-10-03/f1-f3/last-unit-rejected.png),
  [accepted sale retained](audits/2026-10-03/f1-f3/accepted-sale-retained.png),
  [review details](audits/2026-10-03/f1-f3/review-details.png),
  [offline recovery](audits/2026-10-03/f1-f3/offline-recovery.png).
- Detailed traces remain locally in
  `storage/framework/testing/offline-recovery-results/`; they can include
  synthetic authentication/session data and are not copied into shared docs.

The original module probe JSON remains historical failure evidence. Early UI
captures used the old JS build while Blade edits were in progress; they are
not a clean whole-application baseline. The final screenshots above reflect
the verified implementation.

F4–F8 from the audit remain outside this change. P0 remains open for actual-PC
reconnect and manager acceptance, unresolved business/source decisions, enabled
route isolation, measured hosting, and off-server recovery.
