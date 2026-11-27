# Import Operation Run Tracking Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Persist one fail-open `operation_runs` record for each postal-code or Valtera region import.

**Architecture:** Instrument the two import services so CLI and HTTP callers are captured exactly once. A small recorder creates/finishes rows, stores only actor context and safe aggregates, and contains persistence failures.

**Tech Stack:** Laravel 8, PHP, Eloquent, PHPUnit, SQLite in-memory.

**Spec:** `docs/superpowers/specs/2026-11-26-observability-operation-runs-design.md`

## Global Constraints

- Do not add schema or change the public return shape of either import service.
- Never store filenames, paths, CSV rows/values, rejected row details, file contents, or exception messages.
- Recorder failures must not alter business results or replace importer exceptions.
- Keep per-address geocoding, attachment migration, UI, retention, external providers, and deployment out of scope.
- Do not commit; the shared working tree contains unrelated existing changes.

## Review Focus

- Source input contains personal or arbitrary CSV values: persist aggregate counts only; test with a unique secret marker and assert it is absent from stored JSON.
- Import throws after operation start: mark failed and finish it while rethrowing the same exception; test class/message identity.
- Database fails while recording: return the import result or original exception unchanged; test both start and finish write failures.
- Repeated invocation from HTTP and CLI entry points: exactly one operation per service call; exercise the actual command/controller integration where practical.
- Dry-run performs no data writes: status remains completed but stats identify dry-run; assert importer result and database state.

---

### Task 1: Add fail-open operation run recorder

**Files:**
- Create: `app/Observability/OperationRunRecorder.php`
- Create: `app/Observability/OperationRunContext.php`
- Test: `tests/Feature/OperationRunRecorderTest.php`

**Interfaces:**
- `start(string $operation): OperationRunContext`, containing an optional persisted `OperationRun` and monotonic start time.
- `complete(OperationRunContext $context, array $stats = []): void`
- `fail(OperationRunContext $context, Throwable $error): void`
- Accept and persist only scalar numeric counts and boolean flags in `stats`; do not accept arbitrary metadata from callers.

- [x] **Step 1: Write tests** for actor/request context, running-to-completed timestamps and duration, failed status, and safe aggregate stats.
- [x] **Step 2: Run focused tests and confirm expected failures** because the recorder does not exist. Initial run failed with `Target class [App\\Observability\\OperationRunRecorder] does not exist`.
- [x] **Step 3: Implement the recorder** using `AuditContext` and `ObservabilityFailure`; catch all recorder-side throwables and avoid exception text in persistence/logging.
- [x] **Step 4: Add fault-injection tests** for start/update persistence failures and verify they never escape recorder methods.
- [x] **Step 5: Run focused tests** and confirm all recorder behaviors pass: 4 tests.

### Task 2: Track postal-code and Valtera imports

**Files:**
- Modify: `app/Services/PostalCodeImportService.php`
- Modify: `app/Services/ValteraRegionImportService.php`
- Create: `tests/Feature/OperationRunImportTrackingTest.php`
- Existing regression tests: `tests/Feature/ImportPostalCodesCommandTest.php`, `tests/Feature/ValteraRegionImportTest.php`

**Interfaces:**
- Consume `OperationRunRecorder` from Task 1.
- Preserve existing import method signatures and result arrays.
- Operation IDs: `postal_codes.import`, `regions.valtera_import`.

- [x] **Step 1: Write failing integration tests** for successful runs, Valtera dry-run, safe numeric aggregate stats, and one row per invocation.
- [x] **Step 2: Run those tests and confirm they fail** because imports currently do not write operation runs. Initial run had no matching operation row and failed the one-run assertion.
- [x] **Step 3: Wrap each service execution** with recorder start/complete/fail while preserving transaction boundaries and original exceptions; never persist the postal importer `errors` collection.
- [x] **Step 4: Add tests** proving failed imports are recorded and rethrow the original exception unchanged, and recorder failures do not affect success/failure behavior. Recorder start/finish database fault-injection tests pass.
- [x] **Step 5: Run focused import tests** including existing command/service regressions: 14 tests passed.

### Task 3: Verify the complete change

**Files:**
- No additional source changes expected.

- [x] Run the focused observability and import test groups: 14 initial tests passed; final operation-run focused group passed 9 tests.
- [x] Run the full suite with the project's isolated SQLite configuration: 399 tests passed.
- [x] Run PHP syntax checks on changed files and `git diff --check`: all six changed PHP files passed syntax; diff check clean.
- [x] Update the approved design and observability follow-up checklist with exact evidence and remaining limits.
- [x] Whole-scope read-only review found no blockers; clarified the Valtera dry-run preview stat as `postal_codes_would_insert` and reran focused and full suites.

---

Execution note: use the native in-session workflow. Do not delegate or commit because this shared workspace already contains unrelated uncommitted changes.
