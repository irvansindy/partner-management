# GitHub Actions CI — revised C-08b candidate

Status: revised candidate; static/synthetic validation only. **GitHub-hosted CI has not run.**
Baseline audited: `52b774bedae5b90bd9efd8e2c3b6fa3a8465edb7`.

## Audit findings

- The only existing workflow is `.github/workflows/deploy.yml`, triggered by a push to master and using SSH deployment secrets. It remains unchanged, as does `deploy.sh`.
- `phpunit.xml` selects Unit/Feature only. It neither selects MySQL Integration nor provides the standalone raw environment and effective Laravel configuration guards. CI therefore uses an explicit guarded bootstrap and suite directories with `--no-configuration`.
- `scripts/testing` contains the verified local disposable runners and a SHA256 manifest. Those runners assume a registered local engine, existing sandbox, approved local image IDs, and several fixed counts. They remain unchanged. CI imports only definitions, checks their manifest, and never invokes their local execution entrypoints.
- Integration source assumes localhost/root; JavaScript's renderer sets a configuration-cache override. The existing verified snapshot adapters resolve these assumptions. CI reuses those exact adapters in disposable snapshots, retaining assertions. Unit/Feature source is copied without assertion changes; only the test application bootstrap trait is replaced by its existing guarded version.
- Generated root compatibility files and `docker-compose.test.yml` were already untracked. They are neither changed nor included in the CI snapshot.
- `composer.lock` and `package-lock.json` exist. Composer scripts can bootstrap Laravel; dependency installation must disable scripts/plugins before the safety gates.
- Reviewed transitional minimums: Unit 168 tests/1821 assertions; Feature 275/6827; Integration 7/132. Both minima must pass independently. Additions are permitted; reductions require an explicit reviewed baseline update. JUnit problem elements and counters are rejected; legitimate system-out/system-err are permitted. Counts cannot detect replacement of tests with different tests; a reviewed named inventory remains a follow-up.

## Architecture

`.github/workflows/ci.yml` runs on GitHub-hosted `ubuntu-24.04` for `pull_request` and `workflow_dispatch`. One job has a 40-minute limit and cancellation concurrency per PR/ref. Token permissions are `contents: read`; checkout does not persist credentials. There are no environment deployments, secret references, SSH operations, self-hosted runners, or production service connections.

The hosted-only Python entrypoint rejects local/self-hosted execution and Docker selector overrides. Read-only preflight verifies the default native socket, Linux engine identity, and empty container/volume inventory before mutations. This is a separate ephemeral GitHub execution profile, not a replacement for the local registered-project preflight. No registry is generated or modified. The profile does not use Compose; existing effective Compose configurations are untouched.

1. Build an isolated dependency image from a Git-tracked snapshot. Exclude environment files (except the inert `.env.example` fixture), existing storage, caches, vendor, node_modules, and public storage. Symlinks and unsafe archive paths are rejected.
2. Install from lockfiles using `composer install --no-scripts --no-plugins` and `npm ci --ignore-scripts`; no lockfile update, application bootstrap, or production credentials. Dependency acquisition has network access only during image preparation.
3. Create a new internal network and independent tmpfs MySQL database for each of Unit, Feature, Integration, and JavaScript. Generate fresh user/password/root password/app key for each suite. No published ports, host binds, or persistent volumes. Inspect the database image, mounts, network membership, and DNS alias. Capture server UUID through the exact newly created container and compare it through the raw PDO and Laravel guards.
4. Run source in a non-root, read-only container with dropped capabilities, no-new-privileges, private writable tmpfs, and no Docker socket. The original raw guard checks environment consistency, denied overrides, no default route, DNS/IP, database/account/server UUID. The original Laravel guard checks before providers and after bootstrap, connections, storage roots, mail/cache/queue/filesystem drivers, and uncached configuration.
5. Unit and Feature each run all discovered migrations against an empty database, verify the ledger against the current migration inventory, then run migrations again and require unchanged ledger/object counts. Integration uses its own `observability_scratch_*` database and rechecks identity before destructive test setup/teardown. JavaScript uses the verified guarded renderer and original assertions.
6. Stop on the first failure. Do not issue cleanup operations after a rejected gate. After an accepted suite, reverify exact engine, database/container/network identities and ownership before stopping only that database. Resource removal belongs to destruction of the disposable GitHub VM, including cancellation/timeouts. No local container lifecycle commands are executed by local validation.

Runtime uses the existing PHP 8.2/MySQL 8.0 compatibility lines and Composer 2.7. CI Node 22 replaces the old runner's fixed Node 20 binary; Node 22 compatibility remains to be demonstrated on GitHub. Official [Node release status](https://nodejs.org/en/about/previous-releases) lists Node 22 as LTS and Node 18/20 as EOL. [PHP support dates](https://www.php.net/supported-versions.php) put PHP 8.2 security support expiry at 2026-12-31. The Laravel 8 dependency baseline and older tooling warrant a separate upgrade/security review; this milestone does not upgrade application dependencies or production.

## Actions and supply chain

Verified read-only with `git ls-remote` against upstream on 2026-12-15:

| Action tag | Immutable reference |
| --- | --- |
| actions/checkout v4.2.2 | `11bd71901bbe5b1630ceea73d27597364c9af683` |
| actions/upload-artifact v4.6.2 | `ea165f8d65b6e75b540449e92b4886f43607fa02` |

These are verified tag mappings, not claims that the tags are the newest releases. The controller resolves official base-image tags to immutable registry digests once per hosted run and records the exact references and image IDs. Tags are still mutable between runs and OS package repositories are not pinned; byte-for-byte rebuild reproducibility is not established. A dependency or runtime incompatibility must fail the job rather than disable a guard or edit assertions.

## Reports and validation

`ci-reports/summary.json` contains baseline reference evidence, checkout commit, lockfile hashes, resolved base-image references and IDs, each completed suite's status, runtime versions, durations and actual PHPUnit test/assertion counts. A failed gate/suite stops subsequent suites. After the report directory is created, caught preparation or suite failures record a sanitized failure phase/code/exit status; abrupt termination can leave incomplete evidence. The artifact is uploaded with `always()` and seven-day retention; only explicit JSON files are included. JUnit is parsed in memory. Raw environment, credentials, SQL, stack traces, application logs, test names/output, database files and caches are never uploaded. The fixed diagnostic vocabulary deliberately trades raw detail for redaction; a failed phase is a troubleshooting hint, not a complete diagnosis.

Run locally without Docker, SQL, PHP bootstrap, or dependency installation:

```sh
python3 -B scripts/ci/check.py
python3 -B scripts/testing/consolidated.py --self-test
git diff --check
```

Initial candidate results on 2026-12-15 (superseded for Finding 02 by the checkpoint below):

- New CI self-tests: **7/7 PASS**. Includes raw/effective guard equality, unchanged Integration/JS assertion lines, snapshot exclusions/traversal, local execution denial, shell syntax, workflow restrictions, evidence rejection, and acceptance of 451/900 tests.
- Existing consolidated harness self-tests: **PASS**, including manifest, mocked runtime identity/drift, migration archive, Integration and JS checks. These are synthetic, not application regression results.
- Python AST syntax: **PASS**. All generated suite shell programs: `sh -n` **PASS**.
- Workflow YAML: PyYAML BaseLoader parse and explicit trigger/hosted runner checks **PASS**.
- `git diff --check`: **PASS**. Since all candidate files are new/untracked, also check their no-index diffs before staging.
- PHP lint, image build, dependency install, migration execution, Unit/Feature/MySQL Integration/JavaScript application regression: **NOT RUN**. Host PHP and actionlint are unavailable; no Docker operation was used to substitute for them. GitHub's workflow validator has not run.

## Review boundary and remaining validation

No Docker pull/build/restart/cleanup, commit, push, merge, or deploy was performed locally. No application `.env`, deploy file, global guard/configuration, generated compatibility file, local registry, existing test source, or lockfile changed. No data backup/recovery is needed for this candidate because no existing database or persistent resource was touched. Reverting this candidate consists only of removing its five new files after review.

Review the candidate before separately authorizing commit/push. Then run the workflow on a GitHub-hosted runner and inspect all four suite statuses, migration evidence, runtime compatibility and actual counts. CI must not be called PASS before that run. The separate existing deploy workflow still reacts to pushes to master; this candidate does not change or gate deployment. Branch protection/required-check configuration is an external follow-up, not applied here.

Proposed commit: `ci: add isolated GitHub Actions regression profile`

## C-08b.1 remediation checkpoint — historical, incomplete

Acceptance integrity now enforces per-suite reviewed minima. Composer installation
uses --no-autoloader until source is copied. DOCKER_CONFIG overrides are rejected.
Eight CI synthetic tests and the existing consolidated self-tests passed locally.

Remaining review blockers: safety marker parity and exact evidence multiplicity;
post-test scratch emptiness verification; consistent engine identity revalidation
before every mutation; complete container configuration verification; structured
preparation and suite failure evidence with stable codes and durations; actual
runtime versions and hosted compatibility validation. These are not implemented
by this checkpoint. Existing prose describing intended isolation is not evidence
that these outstanding checks have passed. Four database containers may remain
running with up to 4 GiB total database tmpfs capacity; memory consumption requires
hosted measurement or reviewed sequential stopping. VM teardown remains required.

Node 22 remains a candidate only. npm --ignore-scripts avoids installation hooks,
but runtime sufficiency and lockfile compatibility have not been demonstrated.
No verified immutable base-image digests are available in this checkpoint.
Before acceptance, complete the outstanding negative fixtures, then separately
authorize hosted execution and inspect actual versions, gates and all suites.
Deployment remains separate and ungated; branch protection and deployment security
remain follow-up work. Do not approve this checkpoint as completed remediation.

## C-08b.1b — Safety Gate Parity (Finding 02)

Scope: Finding 02 only. Acceptance minima and dependency preparation remain
unchanged. This checkpoint supersedes the safety-parity and scratch-verification
blockers above; other findings remain open. Actual runtime validation is pending
GitHub-hosted execution, and no overall CI PASS is claimed.

| Evidence | Previous CI behavior | Current producer and required lifecycle |
| --- | --- | --- |
| RUNNER_GATE, C05_GATE_BEFORE_PHPUNIT | Missing | Verified runner ENTRY checks raw identity, snapshot env/cache exclusion, Laravel configuration before providers and after bootstrap, callback completion, effective MySQL configuration and DB/account/UUID agreement; once each after migrations for Unit/Feature |
| C05_PHPUNIT_BOOTSTRAP | Produced but not required | Raw guard, snapshot env/cache exclusion, autoload and explicit 512M memory limit; twice for PHPUnit (standalone and PHPUnit bootstrap), once for JavaScript |
| MIGRATION_GATE_EMPTY_SANDBOX | Produced but not required | Verified migration PHP checks raw identity and zero schema objects before and after Laravel bootstrap; once for Unit/Feature |
| MIGRATE_FIRST | Any positive count | Successful migration, exact inventory ledger names and positive batches; once with the current migration inventory count |
| MIGRATE_SECOND_LEDGER_UNCHANGED, C04_MIGRATIONS | Presence only | Successful second migration, identical ledger and object counts with repeated identity/configuration validation; once each |
| C05C_GATE_BEFORE_PHPUNIT | Missing | Successful guarded bootstrap and pre-suite scratch identity/emptiness probe; once |
| C05C_SETUP, C05C_TEARDOWN | Substring counts | Verified adapter checks disposable opt-in, scratch connection configuration and DB/account/UUID before table drops; exact line counts each equal actual JUnit testcase count |
| C05D_BEFORE_JS | Missing | Guarded bootstrap, Node executable/path/version/syntax and executable snapshot tmpfs checks, then successful pre-suite scratch probe; once |
| C05D_AFTER_JS | Missing | Successful JS execution followed by successful post-suite scratch probe; once |
| C05D_RENDERER id/en | Presence only | Verified renderer checks raw/effective Laravel identity and nonempty rendered script; once per locale |
| C05C/C05D_BEFORE_EMPTY and AFTER_EMPTY | Missing | Raw guard followed by independent PDO DB/account/UUID equality and zero tables/views, routines, events and triggers on that same connection; once before and after each scratch suite |

The overlay reuses checksum-verified runner ENTRY and migration PHP. Existing
raw/effective guards and Integration/JS adapters remain unchanged; original test
assertions are retained. Integration uses its generated observability scratch
database; JavaScript uses its independently created disposable testing database.
The empty gate checks the exact expected database and server UUID, not merely a
database name pattern. Feature and JavaScript also check the candidate image's
Node executable and rw/nosuid/nodev executable snapshot tmpfs. These checks do not
establish Node 22 runtime compatibility.

The classifier compares exact safety marker multisets, rejecting missing,
duplicate, invalid and suite-inappropriate PASS evidence, BLOCKED output and
nonzero exit status. It does not require cross-stream ordering because stdout
and stderr are captured separately; generated shell enforces execution ordering.
Failed Integration tests skip the post-check and cannot pass. A failed Integration
post-check preserves its failure status. JavaScript stops before AFTER_JS when
its post-check fails. Baseline test/assertion minima remain enforced.

Validation commands are run separately: CI self-tests, existing consolidated
self-tests, Python AST, generated shell syntax, tracked whitespace and explicit
whitespace checks for all five candidate files, including untracked files.
Synthetic coverage includes valid evidence for all suites, per-marker removal,
duplication and invalid values, migration identity/ledger rejection, Integration
lifecycle loss, scratch failure, missing ID/EN renderer, and mocked generated-shell
post-gate failure propagation. Guard/adapter equality and original assertion
preservation are checked as well.

Checkpoint results: **11/11 CI self-tests PASS**; existing consolidated self-tests
**PASS**; separate AST checks for both CI Python files **PASS**; separate generated
shell syntax check for all four suites **PASS**; tracked whitespace and explicit
checks of all five candidate files **PASS**. Finding 02 implementation and static/
synthetic validation are complete. The overall C-08b.1 remediation remains open.

PHP lint and actual guard/SQL execution remain pending on the hosted runner.
Synthetic tests verify evidence acceptance and control flow, not live database
behavior. Deployment remains separate and ungated; branch protection and
deployment security remain follow-up work. No local runtime execution is needed
for this checkpoint.

## C-08b.1c — Docker Runtime Isolation (Finding 03)

Scope: scripts/ci/run.py, scripts/ci/check.py and this documentation only.
Finding 02 safety evidence and acceptance minima are retained. Findings 04 and 05
are not addressed. Actual GitHub-hosted validation remains pending.

| Isolation area | Before | Current candidate |
| --- | --- | --- |
| Engine | Initial context/socket/Linux check | Capture context, endpoint, engine ID and OS as a tuple; compare before every command through docker_call, including build, pull, create, start, exec and targeted stop |
| Overrides | Selected nonempty environment values | Reject presence, even empty, of DOCKER_, COMPOSE_, BUILDX_ and BUILDKIT_ variables in ambient and supplied command environments; reject context TLS material and SkipTLSVerify |
| Network | Ownership/internal bridge/IPv6 | Exact returned network ID, ownership label, internal bridge, IPv6 false and exact active endpoint membership at lifecycle boundaries |
| Containers | Partial image/mount/security checks | Reusable role-specific identity, image, ownership, state, network ID/membership, port, mount, namespace, device, capability, tmpfs and restart-policy verification |
| Failure | Main loop stops next suite | Safety require failures and command exceptions latch BLOCKED; docker_call refuses all subsequent commands; main also latches unexpected suite exceptions |
| Resources | All database containers remain running | Stop only the exact verified database after suite acceptance and final isolation checks; verify exited state and empty network afterward; no resource removal |

The sole Docker command path uses the captured default context explicitly.
Read-only identity probes verify the default context and native Unix socket before
querying engine identity. No local registry is generated. Identity comparison is
performed immediately before command dispatch; this is not an atomic lock against
concurrent external engine reconfiguration. A fresh hosted VM and exclusive job
ownership remain assumptions. Readiness exec may return a nonzero status while
MySQL initializes; those bounded retries still recheck engine, container and
network. Safety rejection never retries a mutation.

Container profiles share exact ID/image/ownership, single expected network,
no binds/named volumes/additional mounts, no published ports, no privileged mode,
no added capabilities/devices/links or host/shared namespaces, private cgroup
namespace and restart policy no with zero retries. MySQL requires its writable
root filesystem and root entrypoint profile, without imposing runner-only drops.
Its only tmpfs is /var/lib/mysql, rw/nosuid/nodev, size 1073741824 bytes.
The runner requires read-only root, user 65534:65534, exactly CapDrop ALL and
no-new-privileges:true. Its tmpfs configuration is exactly /work/snapshot at
1610612736 bytes with rw/exec/nosuid/nodev/mode=1777 and /tmp at 268435456 bytes
with rw/nosuid/nodev/mode=1777. Additional destinations/options are rejected.

Network inspection expects no active members after creation, only the database
after its start and before/after attached runner execution, and none after the
successful database stop. Container inspection also checks its selected network
before start and after exit; NetworkID may be empty before attachment or after
detachment. During the attached runner command, the controller does not poll
network membership: lifecycle-boundary inspection and in-container guards apply.
Real Docker inspect serialization and endpoint detachment timing must be validated
on the hosted runner; mismatches fail closed and must not be bypassed.

Without stopping databases, four suites could retain up to 4 GiB of database
tmpfs capacity plus database process memory. Successful targeted stop releases
the preceding database's runtime memory/tmpfs before the next suite. Limits are
capacities, not measurements, and other engine/build memory is not included.
There is no prune, broad cleanup, prefix-based deletion or network/volume removal.
After any safety failure, drift, cancellation or timeout, the disposable VM owns
teardown. No existing local persistent data is touched; backup/recovery is not
applicable to these candidate edits.

Synthetic validation: 16 CI tests pass, retaining all 11 previous tests. New
fixtures cover engine capture/drift, per-command identity checks, environment
overrides, network identity/members, container labels/images/IDs, binds/volumes,
published ports, tmpfs options/sizes, security options, capabilities, devices,
privileged mode, namespaces, restart policy and mutation rejection after failure.
These are mocked tests, not live Docker or compatibility results.


## C-08b.1d/e/f — revised runtime preparation and sanitized diagnostics

This revision starts from the checksum-verified C-08b.1c checkpoint (998 lines,
archive SHA-256 fce0c9d6652f7d9a422672b5b9425599446316d48ef7499bdf0ba7ace561e466).
Only scripts/ci/Dockerfile, scripts/ci/run.py, scripts/ci/check.py and this
file change. The CI workflow bytes, local testing harness and deploy files
remain unchanged. Historical checkpoints above describe the earlier candidates.

### Runtime inputs and dependencies

- On a verified GitHub-hosted x86_64 engine, resolve the official Node 22,
  Composer 2.7, PHP 8.2 CLI Bookworm and MySQL 8.0 tags with an explicit
  linux/amd64 pull. Require exactly one repository-matching sha256 digest,
  linux/amd64 image metadata and equality of image IDs when inspecting the
  immutable reference. Build FROM the resolved digest references through ARGs;
  create MySQL by the captured image ID with pull never. No digest is invented.
- Record the exact checked-out Git SHA (must match GITHUB_SHA), both lockfile
  SHA-256 values, base-image references and image IDs. Composer and npm install
  from lockfiles with scripts/plugins disabled as applicable; verify lockfile
  hashes in the build before and after install/autoload. Composer additionally
  checks actual installed platform requirements. Node/npm availability is checked.
- Before each suite, probe actual PHP, Node and Composer versions in the runner
  and reject unexpected compatibility lines. MySQL readiness records the server
  version along with the UUID; the UUID remains private to the safety gate.
  Accept only validated numeric versions in the summary and require the same
  versions across accepted suites. Do not change application lockfiles.
- Digest resolution is immutable within a run, not a reviewed permanent lock
  across runs. Capture the first successful hosted run's digest references for
  subsequent reviewed pinning; apt repositories and indirect acquisition remain
  additional reproducibility limitations. The uploaded checkpoint did not contain
  application lockfiles, so independent review of their exact dependency graph,
  PHP extensions and npm lifecycle needs is pending. Actual image build,
  dependency installation and Node 22/PHP/MySQL compatibility remain unverified.

### Failure evidence

Reports are written atomically in a newly created controller-owned directory
that is not mounted into test containers. Expected and unexpected exceptions
are mapped to a fixed reason-code vocabulary. A record contains phase,
reason_code, exit_code (null when unavailable) and runtime_seconds. Shell
phase markers are diagnostic hints only; the original mandatory safety
markers and JUnit minima still determine suite acceptance. A rejected gate
latches BLOCKED; no cleanup follows rejection. Successful targeted stop is
unchanged. No raw exception messages, arguments, stdout, JUnit, SQL, credentials
or environment are serialized. Local/self-hosted rejection, pre-report
checkout rejection, report filesystem failure or hard job cancellation may
prevent artifact creation; no fabricated completion record is written.

### Validation and outstanding review

The revised candidate passed 22 CI synthetic tests in an offline fixture
workspace, including the original 16 cases, image digest/platform mismatch,
version mismatch, assertion minima/negative counts, sanitized diagnostics,
preparation failure artifact and dependency build contract. Existing bundled
consolidated self-tests passed there using the original V2b.1 harness. The
fixture contains the exported Integration class and synthetic JS/renderer
anchors/migration inventory; it is not the actual full application checkout.
Run both test commands on the actual ThinkPad repository before approval.
No Docker or application regression was executed in the fixture workspace.

Hosted execution, actual Docker inspect serialization, dependency installation,
application regression, immutable cross-run pinning and required checks remain
open. Initial hosted validation must run on a reviewed non-master branch after
explicit approval. This workflow is not a security boundary against a contributor
who can change the workflow or harness. Counts are transitional rather than a
named inventory. The old master-push SSH deployment is still ungated; do not
merge/push master until deployment gating, production readiness and rollback
have been separately reviewed and authorized.

## C-08c.6a — Hosted failure diagnostics candidate

Hosted run 49578971177 (PR #2, head 0b4469bb9c1957580a8c90048008d13e6837645a,
checkout b89431b859f13e2ad1c4fd8758245660eb517a95) completed checkout and
22/22 harness self-tests, then failed isolated regression. Its sanitized
artifact reported Unit, phase phpunit, SUITE_EXIT, exit code 1 and suite
runtime 13.039 seconds. No later suite ran. The artifact did not include JUnit
counts or failing case identifiers, so the application-level cause is unknown.

This revision collects observational evidence before report() can raise.
The original acceptance classifier, minimum counts, test commands, guards,
container isolation, failure latch and workflow are unchanged. For a failed
suite, summary.json now includes a diagnostics object when available:

- Actual MySQL readiness version and strictly numeric, allowlisted runtime
  markers from the runner. These are observations, not a substitute for runtime
  acceptance.
- Exact known safety marker counts and a blocked-marker boolean. Partial,
  duplicate or missing markers do not constitute a successful safety check.
- JUnit status (parsed, missing, duplicate, malformed, oversized or
  not_applicable). For parsed XML, count testcase elements and assertion
  counts, observed problem elements (failures, errors, warnings, risky,
  skipped), and the maximum declared counter for each problem across XML
  aggregates. Maxima are not sums or guaranteed totals; absent counters do not
  prove a problem did not occur. Partial XML may not describe the entire suite.
- At most 50 affected case references, matched to static method identifiers
  in the Git-archived test snapshot and a matching suite-relative file path.
  Data-provider suffixes are not serialized. Unknown paths/methods are omitted
  and counted as unidentified or truncated. Inherited tests and unusual JUnit
  formats may not identify a case. Exception types are a small fixed allowlist
  or 'other'; no exception messages or stack traces are retained.

Diagnostic parsing limits XML to 8 MiB and 100,000 testcase elements, rejects
DTD/entity declarations and malformed/negative numeric counters, and never
uploads raw JUnit, output, arbitrary paths, environment, SQL or credentials.
Diagnostic collection failure does not convert a rejected suite to PASS.
No extra Docker operations are needed after suite rejection. If no JUnit is
written, the next iteration may need a further reviewed diagnostic change;
this candidate does not guess the cause or modify application tests.

Offline validation: 27/27 CI synthetic tests (22 existing and five new) and
existing V2b.1 consolidated self-tests passed in a fixture workspace using the
exported Integration class, synthetic JS/renderer anchors and migration
inventory. No Docker, PHP application regression or hosted rerun was executed
there. Repeat the two self-test commands in the actual repository before commit
review. Keep PR #2 as Draft; only a separately approved non-master push may
trigger the next hosted run. Master and the deployment workflow remain unchanged.

## C-08c.6d — Hosted snapshot view-override remediation candidate

Hosted run 49709613268 (PR #2, head 9ce95e5d1f1315930d29f9099dbf406218639168,
checkout 6d75506e2f300b707613eb6fd035c45b86d4a804) failed Unit with 168 tests,
1800 assertions, one failure and no JUnit errors. Its verified sanitized
artifact identifies `AdminLocaleSwitchUiTest::test_admin_navbars_use_accessible_locale_switch_and_remove_floating_control`.
The source has 22 assertions; the 21-assertion shortfall is consistent with
failure at the first assertion, which requires the locale-switch Blade file.
The artifact intentionally does not expose raw exception details.

The hosted archive used the helper intended for extra local snapshot inputs.
That helper excludes any path component named vendor. The locally verified
snapshot already includes application views, but the hosted whole-tree archive
did not. Applying the original predicate to the checkout's tracked
resources/views/vendor inventory rejects all 43 files (39 AdminLTE, two
Scramble and two translation-manager entries, including repository metadata).
A synthetic tar reproduces the missing locale-switch file without Docker.

This narrowly scoped CI selector preserves tracked application view overrides
under resources/views/vendor/ while using the immutable legacy filter for
all paths and all remaining components. Root vendor dependencies, nested
dependency folders, environment files, VCS metadata, runtime storage/cache
and unsafe archive paths remain excluded or rejected. Only regular files are
copied; symlinks in the newly eligible namespace are rejected. No local
harness, manifest, application source, test assertion, lockfile, workflow,
runtime isolation, guard or baseline threshold is changed.

Two synthetic prepare() tests cover byte-preserving inclusion, exclusions and
unsafe archive entries. Hosted validation remains pending; the new selector
does not turn the previous failed run into a successful regression.

## C-08c.6d follow-up — Complete reviewed vendor namespaces

Hosted run 49712360755 (PR #2, head cbba5a6c21cb7b6c7e854a7019476ae7eea03469,
checkout 9d6cfbdbeca00078694d6a99e46e3d84a7eebcb0) passed Unit with 168 tests,
1821 assertions and 122 migrations, with unchanged second migration pass.
Feature stopped with 275 tests, 6609 assertions and two InvalidArgumentException
errors in MultilanguageAuditTest and SupportingLocalizationTest. Both methods
request admin.tenders.vendor.index, a tracked view still omitted by the first
snapshot remediation. A synthetic prepare() reproduces the missing file.
Raw exception messages remain deliberately unavailable; the exact hosted
failure must be confirmed by retesting.

Audit of the complete checkout tree identified four tracked namespaces with a
vendor path component: resources/views/vendor/ (43 entries),
resources/views/admin/tenders/vendor/ (3), resources/lang/vendor/ (79), and
public/vendor/ (1692). All 1817 entries have regular-file modes. The prior CI
selector preserved 43 and excluded the remaining 1774 entries. To prevent
recurrence, the hosted-only selector now preserves the four reviewed prefixes,
subject to the existing path validation, secondary component exclusions and
regular-file requirement. Published assets add about 62 MB of tracked input;
actual hosted build resource usage remains to be validated.

Root Composer dependencies, arbitrary vendor namespaces, nested dependencies,
environment files, VCS metadata, runtime storage/cache and unsafe paths remain
excluded or rejected. The legacy selector and manifest, application sources,
assertions, lockfiles, workflow, Docker isolation, guards, failure latch and
baseline thresholds are unchanged. Two additional synthetic checks cover the
three newly eligible namespaces and negative exclusion/symlink fixtures across
all four. Unit success is established by run #4; Feature, Integration and
JavaScript acceptance still requires a fresh hosted run.
