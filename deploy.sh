#!/bin/bash
set -euo pipefail

# Fail closed even if an old automation invokes this entrypoint without
# arguments. No Git, Docker, database, filesystem or network mutation.
printf '%s\n' 'BLOCKED: production deployment HOLD; reviewed release executor not installed.' >&2
exit 42
