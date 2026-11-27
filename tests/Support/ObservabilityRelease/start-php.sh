#!/bin/sh
set -eu

mkdir -p /qa/bootstrap/cache /var/www/html/storage/logs \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions /var/www/html/storage/framework/views
for directory in app config database resources routes public vendor composer.json; do
    ln -s "/var/www/html/$directory" "/qa/$directory"
done
ln -s /var/www/html/storage /qa/storage
ln -s /var/www/html/bootstrap/app.php /qa/bootstrap/app.php
chown -R www-data:www-data /qa /var/www/html/storage
exec php-fpm -F -d auto_prepend_file=/var/www/html/tests/Support/ObservabilityRelease/prepend.php
