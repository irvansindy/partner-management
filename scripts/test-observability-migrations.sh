#!/usr/bin/env bash
set -euo pipefail

project_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
mysql_image="${OBSERVABILITY_MYSQL_IMAGE:-mysql:8.0}"
php_image="${OBSERVABILITY_PHP_IMAGE:-partner-management-php:latest}"
mysql_container="partner_observability_mysql_$(date +%s)_$$"
mysql_started=false

cleanup() {
    if [[ "$mysql_started" == true ]]; then
        docker stop --time 10 "$mysql_container" >/dev/null || printf 'Could not stop test container: %s\n' "$mysql_container" >&2
    fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

docker image inspect "$mysql_image" >/dev/null
docker image inspect "$php_image" >/dev/null

docker run --detach --rm --pull never --name "$mysql_container" \
    --network none --tmpfs /var/lib/mysql:rw,size=1g \
    --env MYSQL_ALLOW_EMPTY_PASSWORD=yes \
    --env MYSQL_DATABASE=observability_scratch_contract \
    --label codex.task=observability-wave1-migration \
    "$mysql_image" --innodb-buffer-pool-size=64M --performance-schema=OFF >/dev/null
mysql_started=true

mysql_ready=false
for attempt in {1..60}; do
    if docker exec "$mysql_container" mysql --user=root --batch --execute='SELECT 1' observability_scratch_contract >/dev/null 2>&1; then
        mysql_ready=true
        break
    fi
    sleep 1
done
if [[ "$mysql_ready" != true ]]; then
    printf 'Disposable MySQL did not become ready.\n' >&2
    docker logs --tail 30 "$mysql_container" >&2
    exit 1
fi

docker exec "$mysql_container" mysql --user=root --batch --skip-column-names \
    --execute='SELECT VERSION(), DATABASE()' observability_scratch_contract

docker run --rm --pull never --network "container:$mysql_container" \
    --read-only --tmpfs /tmp:rw,size=128m \
    --mount "type=bind,source=$project_root,target=/workspace,readonly" --workdir /workspace \
    --env APP_ENV=testing --env LOG_CHANNEL=null \
    --env APP_CONFIG_CACHE=/tmp/observability-config.php \
    --env APP_SERVICES_CACHE=/tmp/services.php --env APP_PACKAGES_CACHE=/tmp/packages.php \
    --env DB_CONNECTION=sqlite --env DB_DATABASE=:memory: \
    --env OBSERVABILITY_MYSQL_DISPOSABLE=1 \
    --env OBSERVABILITY_MYSQL_DATABASE=observability_scratch_contract \
    --entrypoint php "$php_image" vendor/bin/phpunit --do-not-cache-result \
    tests/Integration/ObservabilityMySqlMigrationTest.php
