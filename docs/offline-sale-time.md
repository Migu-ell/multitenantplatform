# Offline sale dates

The browser saves the checkout time once, when a cash sale enters the local
queue. Sync sends that saved time as `occurred_at`; retries and reopening the
browser do not replace it with the reconnect time.

The server stores `sales.occurred_at` in UTC with millisecond precision.
`sales.created_at` remains the time the server recorded the sale. Stock changes
and stock logs keep their server processing time. Sales-day totals, monthly
charts, sales history and local stock-movement classification use the sale time.
Daily reporting follows the existing `Asia/Manila` business-day convention.

The new tenant migration only adds a nullable column and its index. It does not
rewrite historical sales. When an older row or browser request has no occurrence
time, reports use its existing `created_at`. An upgraded client's retry can
replay a matching older operation without changing that accepted sale's dates.
For newly timestamped operations, changing the checkout time under the same
operation ID produces a conflict.

Like the existing offline operation metadata, this column refuses rollback
once it contains recorded checkout times. Keep those dates through a forward
fix instead of dropping them.

## Workstation clock

The client sends a UTC ISO timestamp, such as `2026-09-29T15:55:00.123Z`.
Malformed dates and dates more than five minutes ahead of the server are
rejected before sale or stock writes. There is no maximum outage-age rule.
The queue retains rejected entries for review.

Enable automatic date/time synchronization on the pilot PC and verify its
clock during setup. The timestamp is reported by that PC; a plausible but
incorrect past date cannot be detected reliably from the timestamp alone.
Changing the PC clock later does not alter a sale already saved in the queue.
Review that original entry before removing or replacing it.

## Verification

- Browser regression: save on the previous day, reopen offline, then reconnect;
  the submitted and accepted checkout time remains unchanged.
- Lost-response retry: both accepted timestamps stay stable and stock is
  deducted once.
- Server tests: timestamp validation, millisecond persistence, changed-time
  conflicts, and older payload compatibility.
- Reporting tests: Manila midnight/month boundaries, delayed sync, historical
  fallback, cashier isolation and local stock-movement classification.

Run `bash tests/Browser/run-p0.sh` using the isolated browser harness described
in `tests/Browser/README.md`.
