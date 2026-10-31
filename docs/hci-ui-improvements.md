# HCI UI Improvements

Date: 2026-10-31

## Scope and Safety

- Improved shared Blade components and tenant/Super Admin workspaces in place.
- Retained existing theme palettes, saved appearance preferences, routes, role permissions, and business workflows.
- Added no navigation tabs, database migrations, or production business records for this UI update.
- Kept the pre-change layout ZIP backup separate from the source repository.

## Changes

| HCI concern | Implementation |
| --- | --- |
| Consistency | Shared button variants, readable controls, 8px corner radii, consistent headings, compact metrics and spacing. |
| Recognition | Current navigation uses `aria-current`; actions retain descriptive text and icon tooltips. |
| Information hierarchy | Monthly performance is separated from current operations. Revenue and transaction counts have distinct labels. |
| Direct access | Dashboard product, low-stock and ongoing-repair metrics open their corresponding work lists. |
| Filter visibility | Applied search/filter/sort context appears beside lists; clearing filters and changing page size retain appropriate scope. |
| Error recovery | Required-field cues, linked field errors, focusable validation summaries, preserved non-password values. |
| System feedback | Refresh state, product-search status, pending-submission feedback, and accessible notifications. |
| Error prevention | Repeat native form submissions are blocked without disabling payload controls; AJAX, offline POS and confirmation flows retain ownership. |
| Accessibility | Skip links, visible keyboard focus, inert closed mobile drawers, focus return, scrollable dialogs, reduced motion and chart labels. |
| Responsive design | Natural phone-page scrolling, local table overflow, two-column operational metrics, compact monthly headers and legible month selection. |
| Accurate language | Product removal says Archive; unknown historical sale details say Not recorded; repair labels match stored statuses. |

## Verification

46 distinct PHP feature tests passed across these focused suites/selections:

- HciPresentationTest (6)
- HciDashboardLinksTest (1)
- MobileWorkspaceTest (2; includes nine tenant pages and both staff dashboards)
- DashboardPresentationTest (2)
- TenantReportTest (14)
- RecordListSortingTest (2)
- AuthenticationTest (6)
- PasswordResetTest (4)
- PilotRoleWorkflowTest (5)
- InventoryStockWorkflowTest, service selection (2)
- AdminAppearanceTest (2)

Five Node interaction tests passed in `tests/Browser/support/verify-workspace-ux.mjs`.
The existing summary-poller check also passed, including added label/payment assertions.

Build and integrity checks: `npm run build`, `php artisan view:cache`, and `git diff --check`.

Live browser checks covered tenant dashboard, inventory, sales, checkout, staff, quotations, repairs, warranty/RMA, forecast and settings, plus Super Admin dashboard, tenants, reports and settings. Phone checks used a 390x844 viewport; desktop checks used 1440x1000. Product search, pagination/page-size reset, scoped report filters, dialog focus return and mobile navigation were exercised without submitting live sales or altering business records.

## Limits

- This is focused regression and visual verification, not an exhaustive automated end-to-end or WCAG conformance audit.
- The notification bell opens an accessible empty state and activity link; no live notification delivery service was introduced.
- Forecast availability still follows existing data/service eligibility checks; the UI does not invent forecasts or missing imported sale details.
