# Super-admin Observability Console Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give super-admins one read-only page for inspecting all structured observability data stored by the application.

**Architecture:** Add a super-admin-only route and sidebar item. A focused controller validates the active tab and filters, runs a source-specific query with 25-row `simplePaginate`, and prepares redacted allowlisted records for one bilingual tabbed Blade page.

**Tech Stack:** Laravel 8, Eloquent/query builder, Blade, Laravel localization, PHPUnit, SQLite in-memory.

**Spec:** `docs/superpowers/specs/2026-11-26-super-admin-observability-design.md`

## Global Constraints

- Only `super-admin` may see the menu or access the route.
- Do not read raw `storage/logs` files or add a file viewer.
- Do not expose RequestLog legacy URL/IP/User-Agent; BlockedRequest legacy IP/User-Agent/URL/location; ActivityLogs raw IP or free-text description.
- Recursively redact `AuditEventChange` values and legacy activity `data` with `AuditRedactor` at read time.
- Use 25-row `simplePaginate` for each active tab; allow date ranges up to 31 days and reject reversed or longer ranges.
- Default an omitted date range to the most recent 31 calendar days so initial page loads cannot walk all retained history.
- Do not add schema changes, mutations, exports, charts, polling, or retention controls.
- Use the existing AdminLTE visual language with ENERGY 1 / RHYTHM 1 / MOTION 1; keep empty, unavailable, filtered-empty, and validation states understandable in ID/EN.
- Do not commit because this shared workspace already has unrelated uncommitted changes.

## Review Focus

- Guest or non-super-admin requests the page directly: return 401/403; test route middleware and actual access.
- Legacy request/security rows contain raw IP, URL, or User-Agent: ensure these never appear in response HTML; add fixtures containing unique markers.
- Historical audit/activity JSON includes nested credential keys or objects: redact before rendering; assert secret markers are absent.
- Invalid/long date ranges or unknown tab values: reject invalid ranges and fall back safely for unknown tabs; test boundaries including exactly 31 days.
- A source table is unavailable on a partially migrated environment: render that tab's unavailable state without failing other sources; test missing table behavior.

---

### Task 1: Protect the route and expose the menu to super-admins

**Files:**
- Modify: `routes/web.php`
- Modify: `app/Providers/EventServiceProvider.php`
- Create: `app/Http/Controllers/Admin/ObservabilityController.php`
- Test: `tests/Feature/Admin/ObservabilityConsoleAccessTest.php`

**Interfaces:**
- Route: `GET /admin/observability`, name `admin.observability.index`.
- Controller entry: `index(Request $request): View`.
- Access middleware: existing `auth` and `role:super-admin` group.

- [x] **Step 1: Write failing access tests** for guest, authenticated non-super-admin, and super-admin route access; verify the menu is added only for super-admin.
- [x] **Step 2: Run focused tests** and confirm the route was absent (404) before implementation.
- [x] **Step 3: Add the controller shell, route, and localized super-admin menu item** using the application's actual sidebar menu service.
- [x] **Step 4: Run access tests** and confirm expected 302/403/200 behavior and menu visibility.

### Task 2: Add safe, bounded queries for each data source

**Files:**
- Modify: `app/Http/Controllers/Admin/ObservabilityController.php`
- Test: `tests/Feature/Admin/ObservabilityConsoleTest.php`

**Interfaces:**
- Active sources: `requests`, `audit`, `operations`, `security`, `activity`.
- Each source returns a 25-row `simplePaginate` paginator and source-specific filters.
- Date inputs: optional `from` / `to`, no reversed range, maximum 31 days.
- Unknown source falls back to `requests`.

- [x] **Step 1: Write failing controller tests** for each source's query, pagination, tab allowlist, filters, bounded default window, and missing-table state.
- [x] **Step 2: Run tests** and confirm expected failures before implementation.
- [x] **Step 3: Implement source-specific queries** with selected columns and bounded pagination.
- [x] **Step 4: Apply read-time redaction and field allowlists** to audit/activity/operation data and security context.
- [x] **Step 5: Run source query/privacy tests** and verify unique sensitive markers do not reach rendered HTML.

### Task 3: Build the bilingual tabbed page

**Files:**
- Create: `resources/views/admin/observability/index.blade.php`
- Create: `resources/lang/id/observability.php`
- Create: `resources/lang/en/observability.php`
- Test: `tests/Feature/Admin/ObservabilityConsoleTest.php`

**Interfaces:**
- View: `admin.observability.index`.
- View data: `activeSource`, `filters`, source paginator, localized unavailable-source state.
- Pagination and filter links preserve active source and validated query values.

- [x] **Step 1: Add feature tests** for all five sources, source-specific fields, English copy, filter persistence, and empty/unavailable states.
- [x] **Step 2: Run focused tests** and verify failures before implementation.
- [x] **Step 3: Implement the AdminLTE page** with accessible tab links, source-specific tables, escaped/redacted details, and clear empty/unavailable states.
- [x] **Step 4: Run feature tests** and compile Blade templates.
- [x] **Step 5: Check responsive and keyboard behavior** in markup/CSS: links and controls stay keyboard-native, focus-visible is defined, and the table scrolls within its own container at narrow widths. Browser screenshot inspection remains unverified.

### Task 4: Verify the integrated console

**Files:**
- No additional source changes expected.

- [x] Run all observability console tests and existing locale/access tests.
- [x] Run the full suite with isolated SQLite configuration.
- [x] Run PHP syntax checks for changed PHP files, Blade compilation, and `git diff --check`.
- [x] Update the design status and observability scope docs with exact verification evidence and remaining limits.

### Execution rulings

- Ruling: the menu item is added in `MenuService`, not `EventServiceProvider` — page layouts use the custom sidebar component backed by `MenuService`, so the planned event hook would not display in the application's actual navigation. Cost if wrong: an additional AdminLTE-only layout would need its own menu registration.
- Ruling: an omitted date range defaults to today and the previous 30 days — simple pagination limits each request, but unrestricted next-page traversal would otherwise permit browsing all retained history without an explicit range. Cost if wrong: initial pages omit older records until the user selects the dates they need.

---

Execution note: implement inline using the approved shared workspace; do not commit or deploy.
