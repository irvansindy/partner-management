#!/usr/bin/env bash
set -euo pipefail

project_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
mysql_image="${OBSERVABILITY_MYSQL_IMAGE:-mysql:8.0}"
php_image="${OBSERVABILITY_PHP_IMAGE:-partner-management-php:latest}"
nginx_image="${OBSERVABILITY_NGINX_IMAGE:-nginx:1.25-alpine}"
test_prefix="partner_observability_release_$(date +%s)_$$"
mysql_started=false
php_started=false
nginx_started=false
volume_created=false
cleanup() {
    local task_status=$?
    set +e
    if [[ "$nginx_started" == true ]]; then docker stop "$test_prefix-nginx" >/dev/null; fi
    if [[ "$php_started" == true ]]; then docker stop "$test_prefix-php" >/dev/null; fi
    if [[ "$mysql_started" == true ]]; then docker stop "$test_prefix-mysql" >/dev/null; fi
    if [[ "$volume_created" == true ]]; then docker volume rm "$test_prefix-storage" >/dev/null; fi
    return "$task_status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
for image in "$mysql_image" "$php_image" "$nginx_image"; do docker image inspect "$image" >/dev/null; done
docker volume create --label codex.task=observability-release "$test_prefix-storage" >/dev/null
volume_created=true
docker run --detach --rm --pull never --name "$test_prefix-mysql" --network none \
    --tmpfs /var/lib/mysql:rw,size=1g --env MYSQL_ALLOW_EMPTY_PASSWORD=yes \
    --env MYSQL_DATABASE=observability_scratch_release --label codex.task=observability-release \
    "$mysql_image" --innodb-buffer-pool-size=64M --performance-schema=OFF >/dev/null
mysql_started=true
ready=false
for attempt in {1..60}; do
    if docker exec "$test_prefix-mysql" mysql --user=root --execute='SELECT 1' observability_scratch_release >/dev/null 2>&1; then ready=true; break; fi
    sleep 1
done
if [[ "$ready" != true ]]; then printf 'Disposable MySQL not ready.\n' >&2; exit 1; fi

docker run --detach --rm --pull never --name "$test_prefix-php" --network "container:$test_prefix-mysql" \
    --read-only --tmpfs /qa:rw,size=128m --tmpfs /tmp:rw,size=128m \
    --mount "type=bind,source=$project_root,target=/var/www/html,readonly" \
    --mount "type=volume,source=$test_prefix-storage,target=/var/www/html/storage" \
    --mount "type=bind,source=$project_root/docker/php/php.ini,target=/usr/local/etc/php/conf.d/qa.ini,readonly" \
    --workdir /var/www/html --env OBSERVABILITY_RELEASE_DISPOSABLE=1 \
    --env APP_ENV=production --env APP_DEBUG=false --env APP_URL=http://127.0.0.1 \
    --env APP_KEY=base64:YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE= \
    --env APP_CONFIG_CACHE=/qa/bootstrap/cache/config.php --env APP_SERVICES_CACHE=/qa/bootstrap/cache/services.php \
    --env APP_PACKAGES_CACHE=/qa/bootstrap/cache/packages.php --env APP_EVENTS_CACHE=/qa/bootstrap/cache/events.php \
    --env APP_ROUTES_CACHE=/qa/bootstrap/cache/routes.php \
    --env DB_CONNECTION=mysql --env DB_HOST=127.0.0.1 --env DB_DATABASE=observability_scratch_release \
    --env DB_USERNAME=root --env DB_PASSWORD= --env SESSION_DRIVER=file --env CACHE_DRIVER=file \
    --env LOG_CHANNEL=single --env SECURITY_LOG_DAYS=2 --label codex.task=observability-release \
    --entrypoint sh "$php_image" tests/Support/ObservabilityRelease/start-php.sh >/dev/null
php_started=true
ready=false
for attempt in {1..30}; do
    if docker exec "$test_prefix-php" php -r 'exit(@fsockopen("127.0.0.1", 9000) ? 0 : 1);' >/dev/null 2>&1; then ready=true; break; fi
    sleep 1
done
if [[ "$ready" != true ]]; then docker logs --tail 30 "$test_prefix-php" >&2; exit 1; fi
docker exec --user www-data "$test_prefix-php" php tests/Support/ObservabilityRelease/check.php prepare

docker run --detach --rm --pull never --name "$test_prefix-nginx" --network "container:$test_prefix-mysql" \
    --read-only --tmpfs /etc/nginx/conf.d --tmpfs /var/cache/nginx --tmpfs /var/run --tmpfs /var/log/nginx --tmpfs /tmp \
    --mount "type=bind,source=$project_root,target=/var/www/html,readonly" \
    --mount "type=bind,source=$project_root/docker/nginx/default.conf.template,target=/etc/nginx/templates/default.conf.template,readonly" \
    --env PHP_HOST=127.0.0.1 --label codex.task=observability-release "$nginx_image" >/dev/null
nginx_started=true
ready=false
for attempt in {1..30}; do
    if docker exec "$test_prefix-php" php -r 'exit(@fsockopen("127.0.0.1", 80) ? 0 : 1);' >/dev/null 2>&1; then ready=true; break; fi
    sleep 1
done
if [[ "$ready" != true ]]; then docker logs --tail 30 "$test_prefix-nginx" >&2; exit 1; fi
docker exec "$test_prefix-nginx" nginx -t
docker exec --user www-data "$test_prefix-php" php tests/Support/ObservabilityRelease/check.php probe
