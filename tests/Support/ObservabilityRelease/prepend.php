<?php

if (getenv('OBSERVABILITY_RELEASE_DISPOSABLE') === '1') {
    $_ENV['APP_BASE_PATH'] = '/qa';
}
