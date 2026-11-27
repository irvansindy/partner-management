<?php

namespace Tests\Feature;

use App\Events\SecurityAlertEvent;
use App\Helpers\SecurityLogHelper;
use App\Http\Middleware\SanitizeInputMiddleware;
use App\Models\BlockedRequest;
use App\Models\Notifications;
use App\Support\SecurityLogSanitizer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SecurityLogPrivacyTest extends TestCase
{
    private string $logDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logDirectory = sys_get_temp_dir() . '/partner-security-privacy-' . uniqid();
        File::makeDirectory($this->logDirectory . '/logs', 0755, true);
        $this->app->useStoragePath($this->logDirectory);
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'broadcasting.default' => 'null',
            'logging.default' => 'security',
            'logging.channels.security.path' => $this->logDirectory . '/logs/security.log',
        ]);
        Log::forgetChannel('security');
        DB::purge('sqlite');
        require_once database_path('migrations/2025_07_22_155344_create_blocked_requests_table.php');
        require_once database_path('migrations/2025_07_22_155337_create_notifications_table.php');
        (new \CreateBlockedRequestsTable())->up();
        Schema::table('blocked_requests', fn (Blueprint $table) => $table->timestamp('time')->nullable());
        (new \CreateNotificationsTable())->up();
        $this->app->instance('geoip', new class {
            public function getLocation($ip) { return (object) []; }
        });

        $request = Request::create('/f/path-token-secret?token=query-token-secret', 'POST', [
            'custom' => 'payload-secret',
        ], [], [], [
            'REMOTE_ADDR' => '203.0.113.42',
            'HTTP_USER_AGENT' => 'scanner ua-secret',
            'HTTP_AUTHORIZATION' => 'Bearer auth-secret',
            'HTTP_COOKIE' => 'session=cookie-secret',
        ]);
        $request->attributes->set('request_id', '066f7f8a-97f2-4a8f-8ad2-d716738e158f');
        $request->setRouteResolver(fn () => (new Route('POST', 'f/{token}', fn () => null))->name('public.form.submit'));
        $this->app->instance('request', $request);
    }

    protected function tearDown(): void
    {
        try {
            Log::forgetChannel('security');
            File::deleteDirectory($this->logDirectory);
        } finally {
            parent::tearDown();
        }
    }

    /** @test */
    public function security_sinks_store_only_safe_context(): void
    {
        $method = new \ReflectionMethod(SanitizeInputMiddleware::class, 'logThreat');
        $method->setAccessible(true);
        foreach (['BLOCKED_UA', 'HEADER_INJECTION', 'RATE_LIMIT'] as $type) {
            $method->invoke(new SanitizeInputMiddleware(), $type, [
                'reason' => 'User-Agent terlarang: ua-secret',
                'headers' => request()->headers->all(),
                'custom' => 'extra-secret',
                'attempts' => 101,
            ]);
        }
        $this->assertSame(3, BlockedRequest::count());
        $this->assertSame(3, Notifications::count());
        $encoded = BlockedRequest::all()->toJson() . Notifications::all()->toJson();
        foreach (File::files($this->logDirectory . '/logs') as $file) {
            $encoded .= File::get($file->getPathname());
        }
        $this->assertNoSecrets($encoded);
        $this->assertStringContainsString('066f7f8a-97f2-4a8f-8ad2-d716738e158f', $encoded);
        $this->assertStringContainsString('public.form.submit', $encoded);
        $this->assertSame(101, BlockedRequest::where('type', 'RATE_LIMIT')->firstOrFail()->extra['attempts']);
    }

    /** @test */
    public function event_does_not_reintroduce_unsafe_request_data_or_payload(): void
    {
        $snapshot = SecurityLogHelper::createLogData('HEADER_INJECTION');
        $snapshot['ip'] = request()->ip();
        $snapshot['url'] = request()->fullUrl();
        $snapshot['extra']['custom'] = 'extra-secret';
        $snapshot['extra']['headers'] = request()->headers->all();
        $event = new SecurityAlertEvent($snapshot);
        $this->assertNoSecrets(json_encode($event->alert));
        $this->assertFileDoesNotExist($this->logDirectory . '/logs/blocked_requests.log');
        $this->assertSame('066f7f8a-97f2-4a8f-8ad2-d716738e158f', $event->alert['request_id']);
    }

    /** @test */
    public function fallback_context_does_not_copy_original_headers_or_url(): void
    {
        $real = new SecurityLogSanitizer();
        $calls = 0;
        $sanitizer = \Mockery::mock(SecurityLogSanitizer::class);
        $sanitizer->shouldReceive('securityContext')->andReturnUsing(function ($request, $type, $extra) use (&$calls, $real) {
            if (++$calls === 1) {
                throw new \RuntimeException('context unavailable');
            }
            return $real->securityContext($request, $type, $extra);
        });
        $this->app->instance(SecurityLogSanitizer::class, $sanitizer);
        $method = new \ReflectionMethod(SanitizeInputMiddleware::class, 'logThreat');
        $method->setAccessible(true);
        $method->invoke(new SanitizeInputMiddleware(), 'HEADER_INJECTION', [
            'headers' => request()->headers->all(), 'custom' => 'extra-secret',
        ]);

        $this->assertSame(1, BlockedRequest::count());
        $this->assertSame(1, Notifications::count());
        $encoded = BlockedRequest::all()->toJson() . Notifications::all()->toJson();
        foreach (File::files($this->logDirectory . '/logs') as $file) {
            $encoded .= File::get($file->getPathname());
        }
        $this->assertNoSecrets($encoded);
    }

    private function assertNoSecrets(string $encoded): void
    {
        foreach (['path-token-secret', 'query-token-secret', 'payload-secret', 'ua-secret', 'auth-secret', 'cookie-secret', 'extra-secret', '203.0.113.42'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
    }
}
