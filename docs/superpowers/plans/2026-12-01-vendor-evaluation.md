# Vendor Evaluation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build an authenticated vendor evaluation workflow from Purchasing preparation through reviewer, Purchasing Manager, and Purchasing Director scoring and final decision.

**Architecture:** Keep vendor evaluations separate from public registration approvals because the existing approval flow skips parallel reviewers after one decision. Store versioned scoring templates, evaluation revisions, assigned scorecards, evidence references, decisions, and business history as a dedicated aggregate. Do not ship scoring or eligibility rules until the pending business policies are approved.

**Tech Stack:** Laravel, PHP, Blade, Eloquent, database migrations, PHPUnit feature tests, existing role and organization masters, existing company attachment storage patterns.

**Spec:** `docs/superpowers/specs/2026-11-24-vendor-evaluation-design.md`; `docs/superpowers/specs/2026-11-24-vendor-evaluation-erd.md`; `docs/superpowers/specs/2026-12-02-vendor-evaluation-dynamic-rubric-design.md`.

Detailed plan for the template-builder slice: `docs/superpowers/plans/2026-12-02-vendor-evaluation-dynamic-template.md`.

## Global Constraints

- Vendor evaluation measures post-transaction performance and remains separate from registration pre-assessment.
- Admin Purchasing creates an evaluation; each assigned PIC scores and decides; the order is reviewer unit → Purchasing Manager → Purchasing Director, whose decision is final.
- Each assigned approval PIC must submit a score; approval without required scoring is invalid.
- Warehouse T8 means both the Warehouse department and T8 office match.
- Purchasing area is one of Sales, Factory, ICT, or HR and is distinct from the reviewer organization.
- Evaluation results do not automatically change vendor registration status until that policy is approved.
- Do not assume the basis for selecting 10 vendors, scoring rubric, weights, final categories, replacements/delegation, return/reject semantics, or result impact.
- Every PIC assigned to the active unit-review stage must independently score and decide; the stage advances only after all assigned PICs complete, subject to the approved replacement/delegation policy.
- Every assigned PIC, including Manager Purchasing and Purchasing Director, must complete both quantitative measures and a qualitative written assessment before deciding.
- Quantitative totals are computed from the approved rubric; qualitative notes remain visible and are not silently converted into points or mixed into totals.
- Published rubric versions and submitted evaluation decisions/history are immutable; corrections use an approved revision policy.
- Never execute formula/code supplied as rubric configuration. Calculate scores and totals on the server.
- Keep evaluation authorization separate from public form tokens and from registration approval authorization.
- Preserve the behavior of registration approvals; do not globally change their parallel-stage rules.

## Review Focus

- Vendor is not approved or does not satisfy the eventual transaction eligibility rule: reject creation without exposing out-of-scope vendor data.
- One or more required PICs are missing, inactive, or duplicated: prevent submission until the approved PIC replacement/delegation rule is met.
- A score is missing, N/A lacks a reason, or its evidence/denominator is invalid: reject the decision server-side.
- Two PICs submit concurrently or resubmit after finalization: persist at most one decision and preserve the original history.
- A revision is returned or changed after earlier scoring: invalidate/reuse prior scores only as the approved revision policy specifies.

## Execution Gate — Decisions Required Before Database or Workflow Implementation

- [ ] Approve vendor selection basis, including whether “10 vendors” is a fixed limit, how the list is chosen, period, category, and manual exceptions.
- [ ] Approve vendor eligibility: registration status, transaction source, minimum transaction evidence, and treatment of vendors without history.
- [ ] Approve rubric version 1 from the Excel draft or replace it; specify quantitative and qualitative criteria/prompts separately for Purchasing, reviewer unit, Purchasing Manager, and Director. Select the approved quantitative measurement types from ratio, actual-vs-target, checklist, normalized event frequency, or anchored scale.
- [ ] For each criterion, approve measurement unit, period, evidence source, target/SLA, weight, score conversion, and N/A/insufficient-evidence behavior. Decide whether the Excel’s 1–5 scale or the proposed objective percentage model is used.
- [ ] Confirm the user-approved rule in the spec as an explicit stage invariant: every PIC assigned to the active unit-review stage must independently score and decide; advance only after all assigned PICs complete. Define how inactive/duplicate PICs, replacement, delegation, and the reviewer scope per area are handled.
- [ ] Approve return/reject rights, destinations, finality, revision numbering, and which scores/decisions must be repeated after revision.
- [ ] Approve evidence file/reference types, privacy/retention constraints, and whether existing private company attachment storage is reused.
- [ ] Approve whether final scores/categories influence vendor status, future eligibility, notification, or follow-up; otherwise keep outcome informational.
- [ ] Update the business spec and ERD with the approved policies, then review those documents before continuing to Task 1.

## Proposed Implementation Tasks (blocked until the Execution Gate is complete)

### Task 1: Build Master Rubric and Parameter Settings

**Files:**
- Create: migrations/models for `vendor_evaluation_areas`, templates, sections, criteria, and template applicability.
- Create: master settings controller/requests/views, parameter builder, dedicated permission checks, and feature tests for access control, version uniqueness, published-version immutability, quantitative measurement configuration, and qualitative fields.
- Modify: seeders only for the four approved area values and any explicitly approved initial rubric.

**Interfaces:** Users with the dedicated template-management permission configure draft templates and parameters using supported field types; Admin Purchasing can choose only an applicable published version at evaluation creation. Criteria carry validated measurement metadata/weights and qualitative prompts/anchors from the approved rubric. Published edits create a new draft version, never mutate the source version.

- [ ] Write tests proving unauthorized template management is denied; a template without required quantitative and qualitative parts cannot publish; unsupported formula configuration is rejected; and published versions are immutable while copy-to-new-version works.
- [ ] Run the focused migration/template tests and verify failure before implementation.
- [ ] Implement area and rubric persistence with constraints from the approved ERD.
- [ ] Run the focused tests and verify the allowed draft/publish lifecycle.

### Task 2: Create Evaluations by Selecting an Existing Template

**Files:**
- Create: `VendorEvaluationController`, request classes, service, models, migrations, and evaluation views.
- Create: feature tests for Purchasing authorization, vendor eligibility, area/period rules, and revision snapshots.
- Modify: admin menu configuration and ID/EN translation catalogs.

**Interfaces:** Create an evaluation draft for an eligible `CompanyInformation` vendor, area, period, and one applicable published template selected by the creator. Pin its version/criteria into the revision; store owner office/department and required context snapshot.

- [ ] Write tests proving non-Purchasing users and non-vendors cannot create evaluations, no applicable published template blocks creation, and the selected rubric snapshot stays unchanged after master edits.
- [ ] Run focused tests to observe the expected authorization/validation failures.
- [ ] Implement authorized draft creation and a history row in one transaction.
- [ ] Run tests and verify reruns cannot duplicate an evaluation contrary to the approved uniqueness policy.

### Task 3: Configure Reviewer Assignments and Scope

**Files:**
- Create: assignment resolver/configuration service, assignment models/migrations, and tests.
- Modify: evaluation create/edit form and assignment UI.

**Interfaces:** Resolve named PIC assignments by approved area and organization scope; snapshot reviewer, office, department, and division. Validate Warehouse+T8 as a conjunction.

- [ ] Write tests for exact department+office matching, duplicate PIC prevention, missing/inactive PIC behavior, and approved PIC replacement/delegation rules.
- [ ] Implement the assignment resolver and persist the snapshot assignments.
- [ ] Run tests, including cross-department authorization denial.

### Task 4: Capture Scoring and Evidence

**Files:**
- Create: score/evidence models and migrations, private evidence storage service, score request validation, and scorecard views.
- Create: tests for score conversions, evidence checks, N/A, denominator handling, and access control.

**Interfaces:** A scorecard is assignment-scoped; only its assigned PIC can save or submit it. Server computes quantitative results from the pinned rubric/evidence and requires a qualitative assessment before submission.

- [ ] Write failing tests for missing quantitative score, missing qualitative assessment, invalid denominator, invalid evidence, N/A without approved reason, and unauthorized scorecard access.
- [ ] Implement score and qualitative note persistence, with server-side quantitative calculation against the approved formula.
- [ ] Run tests for rounding, boundaries, N/A normalization, missing data, qualitative completion, and narrative separation from numeric totals.

### Task 5: Run Sequential Decisions and Revision Lifecycle

**Files:**
- Create: workflow service, decision/history models/migrations, decision controller and tests.
- Modify: approval inbox only through a separate evaluation entry/filter; retain registration service behavior.

**Interfaces:** One transaction and row lock per decision; enforce assignment actor, active stage, completed scorecard, allowed decision, and next stage. Manager follows the completed reviewer stage; Director is the final stage.

- [ ] Write tests for required PIC completion, Manager→Director order, final state immutability, concurrent submissions, and approved return/reject/revision behavior.
- [ ] Implement stage transitions and append-only decisions/history.
- [ ] Run new workflow tests plus existing approval regression tests.

### Task 6: Lists, Detail, Reporting, Localization, and Audit

**Files:**
- Create: list/detail/history views, reporting query, and translations.
- Modify: `MenuService` and approval inbox presentation where approved.
- Create: feature tests for scope, filters, empty states, localization, and redacted observability audit.

- [ ] Write tests for visibility by role/assignment/organization and ID/EN rendering.
- [ ] Implement list, details, paired quantitative and qualitative summaries, decisions, and safe event audit.
- [ ] Run focused tests and verify sensitive evidence and notes are not exposed outside scope.

### Task 7: Full Regression and Operational Readiness

**Files:**
- Create: deployment/migration runbook and data retention notes.
- Modify: implementation plan statuses and final design documents.

- [ ] Run all module tests and relevant registration approval, attachment, authorization, and observability suites.
- [ ] Verify fresh migration/seeding and migration rollback against a disposable database.
- [ ] Review permissions, file access, retention, indexes, localization, and concurrency behavior before release.
- [ ] Mark the module ready only after all approved policies are implemented and tested.

## Plan Status

Planning resumed on 1 December 2026 at the user's request. The implementation remains blocked at the Execution Gate above. No module code, migration, route, menu, or seed data is authorized by this plan until the business rules are approved.
