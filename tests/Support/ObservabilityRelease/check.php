<?php

if (PHP_SAPI !== 'cli' || getenv('OBSERVABILITY_RELEASE_DISPOSABLE') !== '1'
    || getenv('DB_DATABASE') !== 'observability_scratch_release' || getenv('DB_HOST') !== '127.0.0.1') {
    throw new RuntimeException('Only run this fixture inside the disposable release runner.');
}
$releaseComplete = false;
register_shutdown_function(function () use (&$releaseComplete) {
    if (!$releaseComplete) {
        fwrite(STDERR, "Release fixture did not complete.\n");
        exit(1);
    }
});
require __DIR__ . '/prepend.php';
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Artisan, DB, File, RateLimiter, Schema};
use Illuminate\Support\Str;
use App\Models\{BlockedRequest, Notifications, RequestLog};

function verifyRelease(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

verifyRelease(DB::selectOne('SELECT DATABASE() AS name')->name === 'observability_scratch_release', 'Unexpected database');

if (($argv[1] ?? '') === 'prepare') {
    foreach ([
        '2025_07_22_155352_create_request_logs_table.php' => 'CreateRequestLogsTable',
        '2025_07_22_155344_create_blocked_requests_table.php' => 'CreateBlockedRequestsTable',
        '2025_07_22_155337_create_notifications_table.php' => 'CreateNotificationsTable',
    ] as $file => $class) {
        require database_path('migrations/' . $file);
        (new $class())->up();
    }
    Schema::create('master_activity_logs', function (Blueprint $table) {
        $table->id(); $table->unsignedInteger('user_id'); $table->json('action')->nullable(); $table->timestamps();
    });
    foreach ([
        ['migrate', ['--path' => 'database/migrations/2026_11_05_000002_expand_observability_foundation.php', '--force' => true]],
        ['config:cache', []], ['event:cache', []], ['view:cache', []],
    ] as [$command, $arguments]) {
        verifyRelease(Artisan::call($command, $arguments) === 0, 'Command failed: ' . $command);
        echo $command, ': passed', PHP_EOL;
    }
    verifyRelease(is_file($app->getCachedConfigPath()) && is_file($app->getCachedEventsPath()), 'Missing release caches');
    verifyRelease(is_writable(storage_path('logs')) && is_writable(base_path('bootstrap/cache')), 'Storage/cache not writable');
    for ($days = 1; $days <= 3; ++$days) {
        File::put(storage_path('logs/security-' . date('Y-m-d', strtotime("-$days days")) . '.log'), 'synthetic historical log');
    }
    echo 'compiled_views=', count(File::glob(storage_path('framework/views/*.php'))), PHP_EOL;
    echo 'effective_uid=', posix_geteuid(), PHP_EOL;
    $releaseComplete = true;
    exit;
}

verifyRelease(($argv[1] ?? '') === 'probe', 'Unknown fixture command');

function probeRelease(string $name, string $path, int $expectedStatus, string $agent = 'Observability QA Browser', array $headers = [], bool $logged = true): void
{
    $id = (string) Str::uuid();
    $responseHeaders = [];
    $curl = curl_init('http://127.0.0.1' . $path . '?token=release-query-secret');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 10,
        CURLOPT_USERAGENT => $agent,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'X-Request-ID: ' . $id, 'X-QA-Secret: release-header-secret'], $headers),
        CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$responseHeaders) {
            if (strpos($line, ':') !== false) {
                [$key, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($key))][] = trim($value);
            }
            return strlen($line);
        },
    ]);
    if ($headers) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, 'release-body-secret');
    }
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    verifyRelease($body !== false && $status === $expectedStatus, "$name returned status $status");
    $rows = RequestLog::where('request_id', $id)->get();
    if ($logged) {
        verifyRelease(($responseHeaders['x-request-id'] ?? []) === [$id], "$name has a mismatched/duplicate request ID");
        verifyRelease($rows->count() === 1 && $rows[0]->status_code === $expectedStatus, "$name missing final telemetry");
        foreach (['release-query-secret', 'release-header-secret', 'release-body-secret'] as $secret) {
            verifyRelease(strpos($rows->toJson(), $secret) === false, "$name leaked request data");
        }
        if (in_array($status, [403, 415, 429], true)) {
            verifyRelease(BlockedRequest::where('extra->request_id', $id)->count() === 1, "$name missing security row");
            verifyRelease(Notifications::where('message', 'like', '%' . $id . '%')->count() === 1, "$name missing correlated notification");
            $file = storage_path('logs/security-' . date('Y-m-d') . '.log');
            verifyRelease(is_file($file) && strpos(File::get($file), $id) !== false, "$name missing security file record");
        }
        if ($status === 429) verifyRelease((int) ($responseHeaders['retry-after'][0] ?? 0) > 0, 'Missing rate-limit retry header');
    } else {
        verifyRelease($rows->count() === 0 && !isset($responseHeaders['x-request-id']), "$name unexpectedly entered the HTTP kernel");
    }
    echo $name, ': status=', $status, ', telemetry_rows=', $rows->count(), ', correlation=', $logged ? 'passed' : 'outside-kernel', PHP_EOL;
}

probeRelease('login', '/login', 200);
probeRelease('root-redirect', '/', 302);
probeRelease('guest-json', '/profile', 401);
probeRelease('missing-page', '/__observability_missing__', 404);
probeRelease('blocked-agent', '/login', 403, 'scanner release-agent-secret');
probeRelease('unsupported-content-type', '/login', 415, 'Observability QA Browser', ['Content-Type: text/plain']);
probeRelease('nginx-size-limit', '/login', 413, 'Observability QA Browser', ['Content-Type: application/octet-stream', 'Content-Length: 52428801'], false);

File::put(storage_path('framework/down'), json_encode(['status' => 503, 'retry' => 30]));
try { probeRelease('kernel-maintenance', '/login', 503); }
finally { File::delete(storage_path('framework/down')); }

for ($i = 0; $i < 100; ++$i) RateLimiter::hit('global:127.0.0.1', 60);
try { probeRelease('rate-limit', '/login', 429); }
finally { RateLimiter::clear('global:127.0.0.1'); }

File::put(storage_path('framework/maintenance.php'), '<?php http_response_code(503); echo "pre-rendered maintenance"; exit;');
try { probeRelease('pre-rendered-maintenance', '/login', 503, 'Observability QA Browser', [], false); }
finally { File::delete(storage_path('framework/maintenance.php')); }

verifyRelease(!is_file(storage_path('logs/blocked_requests.log')), 'Legacy security file was recreated');
$securityFile = storage_path('logs/security-' . date('Y-m-d') . '.log');
verifyRelease(count(File::glob(storage_path('logs/security-*.log'))) === 2, 'Security rotation did not retain two daily files');
verifyRelease(count(file($securityFile, FILE_SKIP_EMPTY_LINES)) === 3, 'Expected one warning per security event');
verifyRelease(fileowner($securityFile) === posix_geteuid(), 'Security file was not written by the PHP-FPM user');
echo 'security_rotation=passed, daily_files=2, event_records=3', PHP_EOL;
echo 'mysql_version=', DB::selectOne('SELECT VERSION() AS version')->version, PHP_EOL;
echo 'telemetry_total=', RequestLog::count(), ', security_total=', BlockedRequest::count(), PHP_EOL;
$releaseComplete = true;
