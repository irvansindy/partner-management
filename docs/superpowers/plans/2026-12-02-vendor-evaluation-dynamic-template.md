# Vendor Evaluation Dynamic Template Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let authorized template managers create, version, configure, publish, and archive vendor-evaluation templates with dynamic quantitative and qualitative criteria from supported input types.

**Architecture:** Keep rubric templates versioned and separate from evaluation revisions. A published template version is immutable; edits clone it into a new draft. The builder stores validated structured configuration only, while evaluation revisions pin the selected template version and rubric snapshot. Template authorization uses a dedicated Spatie permission, independent of approver role.

**Tech Stack:** Laravel, PHP, Blade, Eloquent, database migrations, PHPUnit feature tests, Spatie Laravel Permission, existing Menu/SubMenu and ID/EN translation patterns.

**Spec:** `docs/superpowers/specs/2026-12-02-vendor-evaluation-dynamic-rubric-design.md`; `docs/superpowers/specs/2026-11-24-vendor-evaluation-erd.md`.

## Global Constraints

- Only users with the dedicated template-management permission can create, edit, publish, clone, or archive rubric templates.
- Do not grant template-management permission automatically to approvers or all users in a reviewer organization.
- Supported quantitative types are ratio/percentage, actual-vs-target, checklist, and normalized event frequency.
- Supported qualitative types are structured narrative and optional anchored 1–5 rating.
- Do not evaluate or execute arbitrary PHP, SQL, JavaScript, or formula strings from template configuration.
- A published version is immutable and cannot be deleted; changes create a new draft version.
- Evaluation records use a pinned version and parameter snapshot; master changes never rewrite existing evaluations.
- A publishable version must satisfy the approved required quantitative and qualitative rubric policy.
- Do not assume KPI definitions, business weights, targets, thresholds, categories, or initial rubric values that are still pending approval.
- Preserve registration and existing approval behavior.

## Review Focus

- Unauthorized user submits a direct POST to any template mutation route: deny it server-side.
- Malformed or unsupported measurement configuration is submitted: validation rejects it without partially saving a template.
- Published template is edited or deleted through direct requests: reject mutation; permit clone-to-new-draft only.
- Template applicability overlaps or is absent: only explicitly applicable published versions are offered for evaluation creation.
- Master is changed or archived after an evaluation is created: pinned evaluation snapshot and history remain unchanged.

## File Structure

- `database/migrations/*create_vendor_evaluation_*`: template, section, criterion, applicability, and later evaluation snapshot tables from the approved ERD.
- `app/Models/VendorEvaluationTemplate*.php`: version, section, criterion, and applicability relationships/casts.
- `app/Http/Controllers/Admin/VendorEvaluationTemplateController.php`: page actions and redirects only.
- `app/Http/Requests/Admin/*VendorEvaluationTemplate*.php`: validation for template metadata, sections, criteria, applicability, and lifecycle actions.
- `app/Services/VendorEvaluationTemplateService.php`: transactional create/update/clone/publish/archive lifecycle and immutable-version enforcement.
- `resources/views/admin/vendor_evaluation/templates/*`: list, edit/create builder, preview, and lifecycle confirmation views.
- `routes/web.php`: authenticated permission-gated template routes.
- `database/seeders/PermissionsSeeder.php`, `MenusSeeder.php`, and `RolePermissionSeeder.php`: register permission and menu visibility without assigning a hardcoded manager identity.
- `resources/lang/{en,id}`: template management labels, help, and validation copy.
- `tests/Feature/Admin/VendorEvaluationTemplateTest.php`: authorization, builder validation, lifecycle, versioning, and snapshot behavior.

## Proposed Tasks (implementation remains behind the existing business execution gate)

### Task 1: Register the Dedicated Permission and Menu

**Interfaces:** Add permission `vendor-evaluation-template.manage`; routes use Spatie permission middleware; menu visibility uses the same permission. Assignment of that permission remains an explicit role/user administration decision.

- [ ] Add feature tests `unauthorized_user_cannot_view_or_mutate_templates` and `authorized_template_manager_can_open_template_settings`.
- [ ] Run those tests to confirm the current route/menu behavior fails the intended contract.
- [ ] Register the permission idempotently in `PermissionsSeeder` and add its label/translation.
- [ ] Add routes/controller authorization and a menu entry gated by the new permission.
- [ ] Run the focused tests and verify direct route access is denied without the permission.

### Task 2: Persist Versioned Templates and Lifecycle

**Interfaces:** `VendorEvaluationTemplateService::createDraft(array $data): VendorEvaluationTemplate`, `cloneAsDraft(VendorEvaluationTemplate $template): VendorEvaluationTemplate`, `publish(VendorEvaluationTemplate $template): VendorEvaluationTemplate`, and `archive(VendorEvaluationTemplate $template): VendorEvaluationTemplate`. Each operation is transactional and verifies the current version state.

- [ ] Add tests for stable template code, monotonic version number, draft edits, immutable published versions, clone preserving rubric structure, and archive retaining referenced history.
- [ ] Run focused tests to observe missing schema/service behavior.
- [ ] Add migrations/models/constraints for templates, sections, criteria, and area/procurement applicability using the approved ERD.
- [ ] Implement lifecycle operations; only draft versions are editable, and published versions can only be cloned or archived.
- [ ] Run migration and focused lifecycle tests.

### Task 3: Build the Controlled Dynamic Parameter Editor

**Interfaces:** Request validation accepts a discriminated criterion configuration for `quantitative`, `qualitative`, or `mixed`. Quantitative measurement types are `ratio`, `actual_target`, `checklist`, and `normalized_frequency`; qualitative input types are `narrative` and optional `anchored_rating`. Persist metadata as structured JSON validated by allow-listed keys; reject unknown type/configuration keys.

- [ ] Add tests for each supported type, required configuration per type, anchored 1–5 descriptions, evidence/N/A rules, and rejection of executable formula fields.
- [ ] Run focused request tests and verify invalid type payloads fail.
- [ ] Implement create/edit/reorder/remove draft criteria and sections in the Builder UI using existing Blade form patterns.
- [ ] Add server-side preview calculation for supported quantitative types only; browser output is never authoritative.
- [ ] Run focused request/service tests and inspect empty, invalid, and long-template states.

### Task 4: Validate, Publish, and Select Applicable Versions

**Interfaces:** `publish` validates complete quant/qual sections, approved rubric rules, measurement config, and applicability. Evaluation creation receives only published versions matching selected area and procurement kind; it pins version and rubric snapshot.

- [ ] Add tests for incomplete rubric rejection, valid publish, applicability filtering, new-version selection, and preserving existing evaluation snapshots after edits/archive.
- [ ] Run focused tests to observe expected validation failures before implementation.
- [ ] Implement publish validation, applicability filtering, and evaluation snapshot creation using the template service.
- [ ] Verify old and archived versions remain visible in historical evaluations and are unavailable for new evaluation creation.

### Task 5: Localization, Accessibility, and Regression

- [ ] Add Indonesian and English copy for builder fields, states, and validation messages.
- [ ] Add tests for both locales, keyboard-operable parameter reorder controls, and accessible labels/errors.
- [ ] Verify existing registration approval permissions and form links remain unchanged.
- [ ] Run the approved focused and regression suites before release.

## Execution Gate

The existing vendor-evaluation execution gate remains in `docs/superpowers/plans/2026-12-01-vendor-evaluation.md`. In particular, initial rubric values, KPI formulas/weights, vendor eligibility, and approval/revision policies must be approved before publishing an initial production template or implementing the connected evaluation workflow. Empty draft template scaffolding may be implemented only if that gate explicitly allows schema work to begin.

## Status

This plan documents the user-approved dynamic-template approach. No application code, schema, permission, or menu has been changed by creating this plan. Review this plan before choosing an execution method.
