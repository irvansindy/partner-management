# Partner Management testing — C05e.2a repository-local candidate

Run only on a registered local Docker Desktop development project. This iteration removes the active runners’ hardcoded host, repository path, Git commit, and `default` context. It requires an explicitly reviewed full Git commit on a non-main/non-master branch, clean tracked working tree, existing Docker Safety preflight/registry, and the original verified C02/C04 sandbox and C03 files. No production or CI mode is enabled. The exact approved Node image and current migration/test counts remain fixed. HP has not yet been provisioned with this sandbox; do not run there yet.

From the repository root:

```sh
python3 -B scripts/testing/consolidated.py --self-test
python3 -B scripts/testing/consolidated.py --commit FULL_REVIEWED_SHA
python3 -B scripts/testing/consolidated.py --commit FULL_REVIEWED_SHA --run
```

`--self-test` runs synthetic checks only. Preview performs read-only safety checks and temporary snapshot assembly. `--run` executes independent disposable suites sequentially. No pulls, host source binds, development database mutations, or deploy. The approved Docker registry is pinned throughout each run, and each active Docker invocation explicitly checks context, endpoint and engine ID. Registry contents, credentials and reports are not committed. Reports remain in `~/testing-reports`. Old C03 helper source is intentionally retained verbatim to preserve integrity checks; only use the consolidated entry point. The original C02/C04 state and existing wrappers are not changed by installation. Integration/JS still use the tested snapshot adaptations, not permanent source changes. Test harness self-tests do not establish runtime compatibility. C05e.2b will address sandbox provisioning and repository source adaptations, then HP/CI validation separately.

## C05e.2b.1 — local provisioning add-on

All V2a regression Python sources are unchanged. `provision.py` is an additional entry point for verifying the existing C02/C04 sandbox or creating a fresh one on a registered local development machine. Run from the Git root:

```sh
python3 -B scripts/testing/provision.py --self-test
python3 -B scripts/testing/provision.py --commit FULL_REVIEWED_SHA
# Only for a fresh, reviewed preview on a registered development machine:
python3 -B scripts/testing/provision.py --commit FULL_REVIEWED_SHA --apply
```

Existing installations are verified without migration or reset. `--apply` refuses existing/partial state, existing reserved containers/networks/Compose volumes, missing or mismatched local image tags, or an unapproved Node image. Fresh provisioning creates only the dedicated test Compose project, random private state files, the exact legacy C03 compatibility files expected by the validated suites, and a temporary C04 migration runner. The 122 migrations run twice (second pass must be a no-op); no development data or `.env` is imported. No image pulls, named volumes, production mode, or automatic reset. A failure preserves the sandbox for inspection; only the owned temporary migration runner is removed by exact ID and label. Do not invoke the legacy root `scripts/test*.sh` or `scripts/testing-runner.py` on another host: their old CLI remains ThinkPad-specific. Use `consolidated.py` instead.

This is not yet a fully portable CI implementation. HP has not been tested, and fresh provisioning has only synthetic validation. The bundled Integration/JS source overlays and fixed approved Node ID and migration/test counts remain. Keep state, raw reports, root generated compatibility files and test Compose file outside the first runner commit. Do not copy ThinkPad credentials/state to HP. No push or deployment is part of this step.
