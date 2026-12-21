# Production transition — C09.4.3b review candidate

**DEPLOYMENT HOLD.** This is a standalone, intentionally incomplete review
template. It must not be installed or used to start services on any Docker
engine. The current production deployment, legacy server Compose profile,
application, CI workflow and deployment workflow are unchanged.

## Contract and decisions

The production audit observed two canonical services, a shared external
network, a host-mounted source tree, existing PHP and nginx images, port
8084, the PHP worker UID/GID, host-side dependencies and built assets, and
file-backed sessions/cache. The database host was classified only as a
private or non-public IP. This does not establish its network location
or connection health. Retain the existing application configuration,
APP_KEY, DB credentials and DB endpoint without exporting them.

Use a separate versioned release directory rather than resetting the
live www-data-owned checkout or overlaying its local Dockerfiles. Proposed
root: /srv/partner-management/releases/<reviewed-release-sha>. This path is
not created by this patch.

- No build, pull, database service, automatic migration, dependency
  installation, restart, remote login, cleanup, or production mutation.
- Keep both service names and the existing Compose project, shared network
  and port for the eventual approved cutover. Use the reviewed local image
  references with pull_policy: never. A mutable tag is not proof of image
  identity: verify the full locally inspected image IDs before any mutation.
- PHP mounts the new release read-only, the existing .env read-only, existing
  storage read-write, and release-specific bootstrap/cache read-write. The
  release must contain compatible vendor and compiled frontend artifacts.
- Nginx receives only public/ and the public storage target read-only, plus
  the reviewed existing template. Nginx must not receive the .env, private
  attachment directory, sessions or application source tree.
- Use the actual reviewed production PHP ini and nginx template, not an
  assumed equivalent from the development tree. Preserve their checksums.
- Long bind syntax with create_host_path: false prevents unintended
  directory creation. All source and nested target placeholders must be
  prepared and verified first, including the regular .env mountpoint and
  release public/storage symlink to /var/www/html/storage/app/public.
- Storage permissions, effective access for PHP workers, cache behavior,
  public upload routing and symlink containment remain separate acceptance
  gates. Do not use recursive chmod/chown or copy production credentials
  or data to development. No 777 permission is proposed.
- Existing APP_DEBUG=true is a separate urgent security remediation, not
  bundled with this deployment. Review the custom APP_ENV before changing it.

## Unresolved runtime contract (fail closed)

The server Compose audit showed PHP extra_hosts configured and the nginx
PHP_HOST value canonical. The exact extra_hosts map/list and effective
PHP_OPCACHE_ENABLE value were not printed. Never assume a single mapping
or change the value to a default.

The file docker-compose.transition.yml.example is NOT a runnable Compose
profile: all runtime image/path inputs are required without defaults, and
extra_hosts is deliberately an invalid scalar sentinel. Both services have
a review-only profile; a profile alone is **not** a safety boundary because
a caller can explicitly target a service.

scripts/deployment/check_transition.py reads the template and tests a pure
in-memory helper against synthetic legacy contracts (multiple host mappings,
list/map representations, rejected dynamic or malformed values, and
preservation of the opcache setting). It has no real-data rendering
interface, does not call Docker or use production secrets. A future reviewed
renderer must validate the exact checksum of the local legacy Compose source,
and compare all runtime settings, image IDs and expected source paths
against the live audit without printing sensitive values. Extra hosts
may require a separately reviewed compatibility adjustment if not literal.

## Offline acceptance in WSL

From the reviewed development checkout:

    python3 -B scripts/deployment/check_transition.py
    python3 -B scripts/deployment/check.py
    python3 -B scripts/ci/check.py
    python3 -B scripts/testing/consolidated.py --self-test
    bash -n deploy.sh
    git diff --check

This checkpoint checks the template structure, exact bind-source/target
contract, no build/pull and synthetic runtime contract handling, not actual
Compose schema validation or container execution. Do not invoke Compose
against the review template. C09.4.4 and C09.4.5 must resolve the runtime
contract, verify required source paths and permissions, and validate a
fully resolved isolated model before candidate acceptance.

## Release and recovery remain gated

Before cutover, record exact old/new source and local image identities,
verified backups of database, file storage and configuration, a tested
restore and agreed RPO/RTO. Rehearse the application and rollback on
isolated networks and synthetic/non-production credentials and data,
with distinct names and no production port/shared network/persistent mounts.
Only a separately authorized release executor may perform a bounded
cutover with fresh preflight checks.

Keep the old checkout, image and working server Compose profile available
for recovery. Rollback is not a database restore by default; preserve
writes and confirm schema compatibility. Test login, routing through
the existing proxy, assets, authorization, files, sessions and key
business journeys. Define a maintenance window and observation period.
Abort on identity drift, backup/restore failure, missing artifacts,
permission or connectivity failure, application errors or smoke failure.
Explicitly review any rollback or forward fix. No deployment or rollback
is authorized by this patch.
