# Super-admin observability console

Status: implemented locally on 26 November 2026; no deployment performed.

## Intent

Give super-admins one read-only page to inspect the structured observability data already stored by the application. This makes request behavior, business audit records, operation outcomes, security blocks, and legacy activity history accessible without database or server shell access.

## Goals

- Add one **Observability** sidebar entry, visible only to users with the `super-admin` role.
- Protect every route and record query with authentication plus `role:super-admin`; hiding the menu is not authorization.
- Provide five tabs, all backed by server-side paginated database queries:
  1. Requests: `request_logs`.
  2. Audit: `audit_events` with related `audit_event_changes`.
  3. Operations: `operation_runs`.
  4. Security: `blocked_requests`.
  5. Activity: `master_activity_logs` and `activity_logs`.
- Support bounded filters appropriate to each tab: date range, request ID, status/type, operation/action, and actor/user where the source supports them.
- Render Indonesian and English copy using the application's locale switch.
- Keep the page read-only. No editing, deleting, exporting, or command execution.

## Data safety

- Do not read `storage/logs/laravel.log`, `security-*.log`, or other raw files. File viewer scope was explicitly excluded by the selected option.
- Use source-specific allowlisted columns instead of dumping whole model attributes or JSON blobs.
- Request tab must not display legacy URL, IP, or User-Agent columns; show named route, method, status, request ID, actor, timing, response size, and timestamp.
- Security tab must use sanitized `extra` fields (request ID, route, method, IP hash, generic reason, attempts) and must not expose legacy IP, User-Agent, URL, or location fields.
- Audit changes and activity JSON are redacted again at read time with `AuditRedactor`, since historical rows may predate write-time redaction. Escape all text in Blade output.
- Legacy activity descriptions and raw IP addresses are omitted from the UI, following the user's privacy decision.
- Do not render arbitrary JSON keys/values as HTML. Format bounded, redacted values as escaped text.
- No schema changes are needed; if Wave 1 tables are absent on an environment, show a localized unavailable state for that tab without breaking other tabs.

## Page behavior

- A single route serves the selected tab via an allowlisted `source` query value; unknown source values fall back to Requests.
- Each tab has a meaningful empty state, bounded result count (25 per page), and preserved active filters during pagination.
- Filter dates are validated; start cannot exceed end and a date range is limited to 31 days per query to prevent accidental full-history scans. Users can inspect older history by moving the range.
- Initial page load shows a concise explanation and the Requests tab, bounded to the most recent 31 calendar days. Users can inspect older periods by setting both dates. No invented aggregate metrics or chart are added.
- The page follows the existing AdminLTE application layout and ID/EN locale behavior. On narrow screens, tab controls and tables remain usable without page-level horizontal overflow.
- Design read: internal observability console for super-admins, using the existing Partner Management AdminLTE visual language; ENERGY 1 / RHYTHM 1 / MOTION 1. Dense data tables take priority over decorative cards or charts.
- Security details show only allowlisted values from `blocked_requests.extra`: `request_id`, `route`, `method`, `ip_hash`, `reason`, and integer `attempts`.
- Legacy activity detail shows action, subject, actor, time, and request ID. It omits free-text descriptions and raw IP because historical descriptions may contain secrets and IP is personal data. Its `data` snapshot is recursively redacted at read time.

## Approaches considered

1. A separate route/view for every data source. This gives each source a simple query contract but spreads one admin capability across five URLs and templates.
2. One Observability page with five tabs and a server-side query per active tab. This matches the requested single access point while keeping each source query bounded and separate. **Selected.**
3. A unified chronological stream that merges all source tables. This requires normalization, cross-table sorting, and source-specific detail behavior; it makes it harder to inspect each source and adds complexity without a stated need.

## Implementation boundaries

- Add a focused `Admin\ObservabilityController` and a dedicated read-only Blade view.
- Add the route to the existing `auth` + `role:super-admin` route group.
- Add the menu in the existing `BuildingMenu` super-admin branch.
- Add localized labels/messages for Indonesian and English.
- Use Eloquent/query builder allowlists, validated filters, pagination, and redaction before passing records to the view.
- Add tests for super-admin access, rejection of other roles/guests, tab allowlisting, filter validation, pagination bounds, privacy redaction, and each source's query/render behavior.

## Anti-goals

- No raw application or security log file viewer.
- No realtime polling, charts, alert management, retention controls, or pruning.
- No user permission for admin, super-user, or other roles.
- No mutation of observability records.
- No changes to logging or observability writes.

## Acceptance criteria

- Super-admin can open the menu and inspect each of the five data groups.
- Non-super-admin users receive 403 even when visiting the URL directly.
- All lists are paginated and filters cannot select unbounded data windows.
- Sensitive legacy columns and unredacted historic JSON are not exposed by the UI.
- Indonesian/English copy is complete, keyboard navigation works, and empty/error states are clear.
- No schema migration is introduced.

## Implementation verification

- The page is available at `/admin/observability` as `admin.observability.index` and is restricted by `auth` plus `role:super-admin`.
- The visible sidebar is rendered by the application's custom `MenuService`; its Observability item is added there only for super-admins.
- The focused feature suite verifies all five sources, allowlisted output and redaction, role access, bilingual copy, date limits, filtered pagination, and missing-source behavior.
- Focused console suite: 11 tests passed; full suite: 410 tests passed after the final implementation and bounded-default-window check.
- Blade cache compilation and PHP syntax checks passed. Browser-level visual inspection was not run in this workspace.
