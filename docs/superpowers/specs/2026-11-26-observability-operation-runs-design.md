# Operation run tracking for imports

Status: approved and implemented on 26 November 2026. Implementation evidence is recorded in `docs/superpowers/plans/2026-11-26-observability-operation-runs.md`.

## Intent

Record one safe, queryable `operation_runs` entry for each postal-code import and Valtera region import execution. This fills the existing model/table's first runtime use and gives operators duration, outcome, and aggregate counts without retaining source rows or filesystem paths.

## Current behavior

- `PostalCodeImportService::import()` is shared by the Artisan command and the admin upload controller. Instrumenting the service covers both entry points exactly once.
- `ValteraRegionImportService::import()` is called by its Artisan command and supports dry-run mode.
- `operation_runs` already has `request_id`, `user_id`, `actor_type`, `operation`, `status`, JSON `stats`/`metadata`, `started_at`, `finished_at`, and `duration_ms`.
- `GeocodeAddressJob` is dispatched once per address. Per-address rows are excluded for now because they can grow rapidly and no retention policy exists.

## Scope

- Track `postal_codes.import` and `regions.valtera_import` at their service boundaries.
- Capture actor and request context through the existing `AuditContext` when available; Artisan runs naturally have system actor and no request ID.
- Record terminal statuses (`completed`, `failed`; dry-run remains `completed` with a `dry_run` stat), start/end timestamps, monotonic duration, and aggregate counts returned by importers.
- Store only fixed operation names and safe aggregate stats. Do not store filenames, paths, CSV rows, rejected row values, exception messages, or file contents.
- Keep observability fail-open: inability to create/update an operation run must not alter importer output or replace its exception. Reuse `ObservabilityFailure` for a minimal, protected warning.
- On importer failure, persist `failed` and finish time where possible, then rethrow the original exception unchanged.
- Do not instrument `GeocodeAddressJob`, attachment migration, export operations, or other business flows in this change.
- Do not add schema, UI, retention/pruning, external provider, deployment, or worker monitoring changes.

## Approaches considered

1. Instrument each command handler. This misses postal-code imports initiated from the admin controller and can duplicate records if command logic later calls another instrumented layer.
2. Instrument both import services. This records one run per actual import execution regardless of entry point, and is the recommended approach.
3. Add a generic wrapper around every Artisan command/job. This broadens data collection and couples unrelated operations to the first use case.

## Proposed implementation details

- Add a small operation-run recorder/service that starts and finishes rows while containing its own persistence failures.
- Wrap each import service's existing work in that recorder, preserving its public return shape and transaction behavior.
- Normalize result arrays into aggregate numeric stats only; omit the `errors` list from persisted stats because it contains source values.
- For Valtera dry-run, name the postal-code preview count `postal_codes_would_insert`; use `postal_codes_inserted` only after a real import.
- Use `hrtime()` for elapsed duration and clamp/normalize output to the existing unsigned duration column.
- Add tests for success, dry-run, importer exception, preservation of original exception/result, safe stats, actor/request context, and recorder database failures.

## Acceptance criteria

- Each import invocation creates at most one `operation_runs` row.
- Successful and failed invocations have coherent status and timestamps; dry-run is identifiable without implying database writes.
- Persisted stats contain counts only, never CSV values, filenames, or paths.
- A recorder failure does not change the import's business result or exception.
- Existing import behavior and command/controller responses remain unchanged.

## Implemented decisions

- Use concise stable operation identifiers `postal_codes.import` and `regions.valtera_import`.
- Record only numeric aggregate counts and the boolean dry-run flag; no source provenance is persisted.
- Keep geocoding excluded until batch aggregation and retention are designed.

Final review found no blockers. The dry-run preview count was explicitly labeled `postal_codes_would_insert` so it cannot be mistaken for a database write.
