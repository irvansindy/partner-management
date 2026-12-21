# Production release gate — C-09.3c.1 candidate

Baseline: `313277f7755b6b88a26c842ebe80cfdd6c325995` (Draft PR #2).
Status: implementation candidate; **DEPLOYMENT HOLD**. Neither the hosted
workflow nor a real production preflight has run. Do not enable or dispatch the
disabled deployment workflow; do not merge this PR until the release decision.

## What changed

- Deployment is no longer triggered on push. The candidate uses only
  `workflow_dispatch`, a required 40-character lowercase commit SHA, the
  `production` environment, a repository-wide production concurrency group
  with cancellation disabled, a five-minute job timeout and read-only contents
  permissions.
- The single job, after environment protection rules, checks the repository,
  event, exact `refs/heads/master`, dispatch SHA, and current master SHA via a
  bounded GitHub API request. It never substitutes a newer commit. Inputs go
  through the environment, not expression interpolation into shell code.
- No checkout, SSH action, production credential, production network access,
  Docker action, database action or deployment is included. The last step
  deliberately fails with `DEPLOYMENT_HOLD` even if the identity check passes.
  A green deployment result must never be inferred from the identity check.
- The old `deploy.sh` entry point unconditionally exits 42. Its destructive
  reset, unbounded wait, broad permissions, automatic migration and force
  recreation are removed rather than retained behind an unreviewed switch.
- A separate, read-only production identity gate is proposed for later review.
  It verifies a root-owned local policy, exact host and current source SHA,
  expected Docker context/socket/engine, shared network and the two existing
  application containers including project and mount identities. It rechecks
  engine and source identity after inspection. It prints only fixed reason codes.
  It cannot build, pull, create, restart, remove, exec, run SQL or deploy.
  No actual server identifiers, secrets or private endpoints are embedded in the
  checked-in policy; the expected values come from the operator's local audit.

## GitHub configuration

The operator has already disabled the old deployment workflow manually.
The ruleset protects `master` and requires the `regression` CI check. The
`production` environment admits only master (no tags), requires the existing
owner's approval and disallows admin bypass. Self-review remains permitted for
the single-maintainer case. It is not independent review.

A ruleset covers branch updates, whereas the environment protects workflow jobs
that reference it. Neither proves server or database readiness. The old
workflow definition still exists on master until controlled merge, so its
disabled state is critical. Do not merge, enable, rerun or dispatch it now.
Do not transfer or add credentials during this checkpoint.

## Local verification

From the reviewed development branch, an operator may run:

```bash
python3 -B scripts/deployment/check.py
python3 -B scripts/ci/check.py
python3 -B scripts/testing/consolidated.py --self-test
bash -n deploy.sh
git --no-pager diff --check
```

The new checks require Python 3.10+ and PyYAML (already used for CI YAML
validation). If PyYAML is unavailable, stop rather than installing into
production. They execute only the candidate shell blocks with a local fake
`gh`, and mock all production identity reads. Do not execute the old deployment
workflow or a live production gate as part of static validation.

The standalone candidate was tested in a temporary fixture containing the
exact two original Git blobs. Full repository and GitHub-hosted validation are
separate. The existing CI workflow and application tests are unchanged.

## Production identity gate: interface only, not authorization to run

A later reviewed installation must use an isolated, root-owned copy outside the
live application repository, root-owned non-writable parent directories, and
a local regular policy file with mode 0600. Use an isolated Python interpreter
(e.g. `python3 -I -B`); never execute as root from a www-data-writable checkout.
The policy schema has exactly these keys: `host`, `engine_id`, `network_id`,
`current_sha`, and `containers` (exactly partner_php and partner_nginx mapped
to their full container IDs). Fill values from independently reviewed local
inventory, not data from a workflow or an automatically refreshed probe.
A changed container ID or current source SHA is a blocker, not permission to
re-baseline automatically. Do not put real policy values in this public repo.

The interface accepts `--policy /absolute/path/to/policy.json`. Live invocation
and policy installation are explicitly deferred. A PASS is an identity
observation at one point in time, not a lease and not deployment permission.

## Release gates still outstanding

| Gate | Required evidence |
|---|---|
| C-09.4 Compatibility | Determine exact live Compose profile, local Dockerfile collision, bind sources, worker UID/GID, host-mounted dependency and frontend artifact compatibility. Preserve local .env, storage, uploads, links, and server-only configuration. Resolve tracked mode-only drift without broad chmod/chown. Review the database target and schema compatibility without exposing secrets. |
| C-09.5 Recovery | Verified separate backup of database, persistent storage and server config with controlled access, provenance/checksums, bounded restore rehearsal on an isolated instance, and retained previous working image/source identity. Define explicit RPO/RTO and owner signoff. Backup presence alone is insufficient. |
| C-09.6 Rehearsal | Rehearse exact deployment candidate and rollback without using live services, shared network or live credentials. Prove application smoke checks, routing, auth, migrations only on isolated DB, cache behavior and storage preservation. |
| C-09.7 Final review | Review immutable release SHA, CI for the applicable source, executed rehearsal and recovery evidence; agree maintenance window, health thresholds, permissions, host key fingerprint, secrets scoping and explicit operator approval. |

Only after those gates may a subsequent reviewed patch implement the actual
deployment executor and SSH transport (host-key verification, least privilege,
bounded waits and host-side locking, exact checked-out SHA, fresh preflight
before mutations, a trusted backup/restore gate and no broad cleanup).
The manual workflow must recheck the exact SHA immediately before any
authorized action; a candidate must not silently advance to a newer master.
Require fresh approval for production mutations. Do not auto-rollback schema
changes: code/image rollback is safe only if schema and externally visible
state are compatible. If a backup/restore or compatibility gate fails, stop.

Post-deployment acceptance will require the target container health and
application smoke checks through local and reverse-proxied endpoints, a
bounded observation period against agreed error/latency thresholds, and an
operator decision between rollback or forward fix. A successful container
startup or CI run is not proof of application health.

Current checkpoint does not change CI, repository visibility, production
Compose/Dockerfiles, environment secrets, shared services, local user
configuration or production data.
