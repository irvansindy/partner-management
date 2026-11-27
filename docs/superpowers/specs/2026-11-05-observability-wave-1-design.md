# Observability Wave 1 Design

Updated 24 November 2026 to reflect the implemented telemetry boundary and non-destructive rollback contract. See [schema and rollback](../../observability-schema-rollback.md) for verified SQLite/MySQL behavior.

## Intent

Build a backward-compatible observability foundation for partner-management. Every HTTP request receives a correlation ID, audit records are structured and redacted, request telemetry identifies its actor and duration, and security logging cannot turn a rejected request into a server error.

## Goals

- Add audit, audit-change, and operation-run storage without removing legacy activity tables. Audit writes append records by application convention; operation status can change.
- Provide native services for audit context, value redaction, and before/after diffs.
- Propagate one request ID through request attributes, response headers, logs, request telemetry, and audit events.
- Repair security event persistence and add a rotating security log channel.
- Keep normal application behavior available when observability persistence fails.

## Non-goals

- No module-specific CRUD instrumentation beyond the existing observer in Wave 1.
- No audit administration UI, pruning command, external provider, or legacy-table contraction.
- No raw request/response bodies, passwords, tokens, cookies, authorization headers, or binary files in observability records.

## Constraints

- Laravel 8 and the current dependency set remain unchanged.
- Schema changes expand additively. Code rollback retains expanded schema and data; destructive contraction is a separate migration.
- Existing `activity_logs`, `master_activity_logs`, and `request_logs` readers continue working.
- Existing unrelated working-tree changes remain untouched.

## Approaches

1. Install a third-party audit package. Rejected because it introduces migration and behavioral risk before the current native logging is stabilized.
2. Replace legacy activity tables immediately. Rejected because it is destructive and prevents a mixed-version rollout.
3. Extend the native implementation with audit tables and compatibility columns. Selected because it supports compatible code rollback, is testable, and preserves current readers.

## Design

`RequestIdMiddleware` is the first application middleware after trusted proxies. It accepts a valid correlation identifier or creates a UUID, stores it on the request, shares it with the logging context, and adds it to the response.

`AuditContext`, `AuditRedactor`, `AuditDiff`, and `AuditLogger` are focused native services. The logger writes an `audit_events` record plus optional `audit_event_changes`, catches persistence failures, and emits a sanitized warning. The existing `UserActivityLogger` remains operational during the compatibility window.

`RecordRequestTelemetry` records actor, correlation, final status, duration, and response size on Laravel's RequestHandled event after exception rendering. `SanitizeInputMiddleware` owns security checks and independent fail-open security sinks using one rotating file channel and a local integration event.

Append-only is not enforced as database immutability. Eloquent/SQL updates and deletes remain possible and audit changes still cascade when their parent is deleted. Operation runs and legacy activity summaries can be updated. Stronger immutability/access controls and pruning are outside Wave 1.

## Rollout and rollback

Forward rollout: deploy code and expand-only migration, run migrations, clear caches, then verify request headers and new table writes. Old readers continue using legacy tables.

Rollback: restore a compatible application revision while retaining expanded schema and audit data. This release's down method deliberately performs no DDL on SQLite or MySQL, including for objects it created, because ownership of preexisting schema is unknown. Laravel can roll back the migration history entry; reapplying up keeps existing objects and registers the entry again. Do not execute the destructive down implementation from older revisions. Schema contraction requires a separate reviewed migration and retention decision.
