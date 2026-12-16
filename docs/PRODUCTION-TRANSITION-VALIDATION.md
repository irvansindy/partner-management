# Production transition candidate acceptance - C09.4

Status: **STATIC CANDIDATE ACCEPTED FOR DEVELOPMENT REVIEW**.
Production deployment remains on HOLD. This document records operator-reported
audit and test results; it does not authorize a production change.

## Reviewed baselines

- Production source: `02e43bd02c5b6152d8afce459eaeee4014eec267`.
- Development parent: `55a3443d2d77a8c3eb70d9b6c783e0608f582a94`.
- Existing CI run #7: successful hosted regression for the development parent
  and its tested PR integration; this is not a hosted run of the new candidate.
- Existing deployment workflow and deployment HOLD entrypoint are unchanged.

## Evidence summary

| Gate | Evidence |
|---|---|
| Production inventory and configuration | Read-only identity, source, image, network, configuration and dependency checks passed. |
| Transition template | Integrity and eight offline transition tests passed; eight deployment safety and 31 CI safety self-tests passed; consolidated tests passed. |
| Persistent storage | Metadata inventories reconciled 8,032 files, including 7,875 files under application storage outside the known public/private areas. Preserve all data. |
| Shared production safety | Mount-boundary and release-path checks passed; remaining storage audit completed with restricted traversal and resource limits. |
| Synthetic permissions | WSL fixture verified PHP read/write, Nginx public read-only, private/internal denial, protected environment, host-owner access and default ACL inheritance; fixture removed. |
| Runtime contract | Reviewed PHP environment value matched live runtime; one literal extra-host mapping matched live runtime. Internal mapping values are not included in Git. |
| Compose compatibility | Compose v5.1.3 accepted the synthetic resolved model and rejected the unresolved template; normalized model invariants passed. Synthetic fixture removed. |

## Candidate scope

- The example Compose template remains deliberately incomplete and fail-closed.
- The pure runtime-contract helper has no production rendering or execution CLI.
- No existing workflow, application assertions, deployment entrypoint, Compose
  production profile, database, network or persistent data is changed.
- No real production paths are created, permission changes applied, images
  built or pulled, or services started by this checkpoint.
- Keep actual local config, full image identity, exact host mappings, secrets,
  and backup manifests in restricted operator-controlled records, not Git.

## Outstanding release gates

1. Verify a separately stored backup of database, all persistent storage,
   existing configuration, current source and working image identities.
   Test the restore on an isolated target; define RPO and RTO.
2. Materialize and verify a release-specific artifact and a fully resolved
   runtime model with reviewed local inputs; no production credentials,
   persistent mounts, shared network or canonical service names/port in live rehearsal.
3. Rehearse effective PHP/Nginx access, application behavior, upload/private
   storage isolation, file sessions, caches, asset and proxy paths, smoke tests,
   and recovery. WSL ACL results do not establish production ACL functionality.
4. Review existing world-writable storage, overly broad read permissions on .env and
   enabled application debug as separate security remediation. Do not remove
   unclassified files or modify production permissions without recovery evidence.
5. Review deployment and rollback evidence, exact release identity, maintenance
   window, user approval, and live preflight before any authorized cutover.
   Do not revert database state by default when rolling back application code.

The production deployment HOLD and disabled deployment workflow remain in
force. Static acceptance is not a claim of production readiness.
