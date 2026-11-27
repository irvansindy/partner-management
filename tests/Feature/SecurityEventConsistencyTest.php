<?php

namespace Tests\Feature;

use App\Events\SecurityAlertEvent;
use App\Helpers\SecurityLogHelper;
use App\Http\Middleware\SanitizeInputMiddleware;
use App\Models\{BlockedRequest, Notifications, RequestLog};
use App\Support\SecurityLogSanitizer;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\{DB, Event, File, Log, Schema};
use Tests\TestCase;

class SecurityEventConsistencyTest extends TestCase
{
    private string $temporaryStorage;
    private string $requestId = '066f7f8a-97f2-4a8f-8ad2-d716738e158f';

    protected function setUp(): void
    {
        parent::setUp();
        $this->temporaryStorage = sys_get_temp_dir() . '/partner-security-consistency-' . uniqid();
        File::makeDirectory($this->temporaryStorage . '/logs', 0755, true);
        $this->app->useStoragePath($this->temporaryStorage);
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'logging.default' => 'single',
            'logging.channels.single.path' => $this->temporaryStorage . '/logs/app.log',
            'logging.channels.security.path' => $this->temporaryStorage . '/logs/security.log',
            'logging.channels.security.level' => 'warning',
        ]);
        Log::forgetChannel('single');
        Log::forgetChannel('security');
        DB::purge('sqlite');
        require_once database_path('migrations/2025_07_22_155344_create_blocked_requests_table.php');
        require_once database_path('migrations/2025_07_22_155337_create_notifications_table.php');
        (new \CreateBlockedRequestsTable())->up();
        Schema::table('blocked_requests', fn (Blueprint $table) => $table->timestamp('time')->nullable());
        (new \CreateNotificationsTable())->up();
        $this->bindRequest($this->requestId);
    }

    protected function tearDown(): void
    {
        try {
            Log::forgetChannel('single');
            Log::forgetChannel('security');
            File::deleteDirectory($this->temporaryStorage);
        } finally {
            parent::tearDown();
        }
    }

    /** @test */
    public function one_event_has_one_rotating_file_record_and_the_same_context_in_every_sink(): void
    {
        $received = [];
        Event::listen(SecurityAlertEvent::class, function ($event) use (&$received) { $received[] = $event; });
        $this->recordThreat();

        $blocked = BlockedRequest::query()->sole();
        $notification = Notifications::query()->sole();
        $this->assertCount(1, $received);
        $files = File::glob($this->temporaryStorage . '/logs/security-*.log');
        $this->assertCount(1, $files);
        $lines = file($files[0], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertCount(1, $lines);
        $this->assertFileDoesNotExist($this->temporaryStorage . '/logs/blocked_requests.log');
        preg_match('/\{.*\}/', $lines[0], $matches);
        $fileContext = json_decode($matches[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('RATE_LIMIT', $fileContext['type']);
        unset($fileContext['type']);
        $this->assertSame($blocked->extra, $fileContext);
        $this->assertSame($blocked->extra, $received[0]->alert['extra']);
        $this->assertSame($blocked->time, $received[0]->alert['time']);
        $this->assertSame($this->requestId, $received[0]->alert['request_id']);
        $this->assertStringContainsString($this->requestId, $notification->message);
        $this->assertSame('RATE_LIMIT', $notification->type);
        $this->assertSame(101, $fileContext['attempts']);
        foreach (['path-secret', 'query-secret', 'ua-secret', 'auth-secret', 'payload-secret', '203.0.113.42'] as $secret) {
            $this->assertStringNotContainsString($secret, $lines[0] . $blocked->toJson() . $notification->toJson() . json_encode($received[0]->alert));
        }
    }

    /** @test */
    public function constructing_an_event_preserves_its_snapshot_without_io_or_reading_a_later_request(): void
    {
        $data = SecurityLogHelper::createLogData('RATE_LIMIT', ['attempts' => 101]);
        $this->bindRequest('166f7f8a-97f2-4a8f-8ad2-d716738e158f');
        $event = new SecurityAlertEvent($data);

        $this->assertSame($this->requestId, $event->alert['request_id']);
        $this->assertSame($data['extra'], $event->alert['extra']);
        $this->assertSame($data['time'], $event->alert['time']);
        $this->assertCount(0, File::files($this->temporaryStorage . '/logs'));
    }

    /** @test */
    public function security_notifications_remain_local_without_initializing_a_network_broadcaster(): void
    {
        $factory = \Mockery::mock(BroadcastFactory::class);
        $factory->shouldNotReceive('event');
        $factory->shouldNotReceive('connection');
        $this->app->instance(BroadcastFactory::class, $factory);
        $received = 0;
        Event::listen(SecurityAlertEvent::class, function () use (&$received) { ++$received; });

        $this->recordThreat();
        $this->assertSame(1, $received);
        $this->assertSame(1, BlockedRequest::count());
        $this->assertSame(1, Notifications::count());
    }

    /** @test */
    public function rotation_keeps_the_configured_daily_files_and_does_not_touch_historical_legacy_files(): void
    {
        config(['logging.channels.security.days' => 2]);
        $legacy = $this->temporaryStorage . '/logs/blocked_requests.log';
        File::put($legacy, 'historical content');
        for ($days = 1; $days <= 3; ++$days) {
            $date = date('Y-m-d', strtotime("-$days days"));
            File::put($this->temporaryStorage . "/logs/security-$date.log", "historical $days");
        }
        $this->recordThreat();

        $this->assertCount(2, File::glob($this->temporaryStorage . '/logs/security-*.log'));
        $this->assertFileExists($this->temporaryStorage . '/logs/security-' . date('Y-m-d') . '.log');
        $this->assertFileExists($this->temporaryStorage . '/logs/security-' . date('Y-m-d', strtotime('-1 day')) . '.log');
        $this->assertSame('historical content', File::get($legacy));
        $this->assertSame(1, BlockedRequest::count());
        $this->assertSame(1, Notifications::count());
    }

    /** @test */
    public function minimal_fallback_context_has_the_same_request_id_across_all_sinks(): void
    {
        $sanitizer = \Mockery::mock(SecurityLogSanitizer::class);
        $sanitizer->shouldReceive('securityContext')->once()->andThrow(new \RuntimeException('context unavailable'));
        $this->app->instance(SecurityLogSanitizer::class, $sanitizer);
        $received = [];
        Event::listen(SecurityAlertEvent::class, function ($event) use (&$received) { $received[] = $event; });
        $this->recordThreat();

        $this->assertSame($this->requestId, BlockedRequest::query()->sole()->extra['request_id']);
        $this->assertStringContainsString($this->requestId, Notifications::query()->sole()->message);
        $this->assertCount(1, $received);
        $this->assertSame($this->requestId, $received[0]->alert['request_id']);
        $this->assertSame('Security event', $received[0]->alert['extra']['reason']);
        $file = File::glob($this->temporaryStorage . '/logs/security-*.log')[0];
        $this->assertStringContainsString($this->requestId, File::get($file));
    }

    /** @test */
    public function rejected_http_request_is_correlated_with_telemetry_and_all_security_sinks(): void
    {
        Schema::create('request_logs', function (Blueprint $table) {
            $table->id();
            foreach (['type', 'ip', 'user_agent', 'url', 'extra', 'time', 'request_id', 'user_id', 'actor_type', 'method', 'route_name'] as $column) {
                $table->text($column)->nullable();
            }
            foreach (['status_code', 'duration_ms', 'response_size'] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
            $table->timestamps();
        });
        $received = [];
        Event::listen(SecurityAlertEvent::class, function ($event) use (&$received) { $received[] = $event; });
        $request = Request::create('/f/path-secret?token=query-secret', 'GET', [], [], [], [
            'HTTP_USER_AGENT' => 'scanner ua-secret',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUEST_ID' => $this->requestId,
        ]);
        $response = $this->app->make(Kernel::class)->handle($request);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame($this->requestId, $response->headers->get('X-Request-ID'));
        $this->assertSame($this->requestId, RequestLog::query()->sole()->request_id);
        $this->assertSame($this->requestId, BlockedRequest::query()->sole()->extra['request_id']);
        $this->assertStringContainsString($this->requestId, Notifications::query()->sole()->message);
        $this->assertCount(1, $received);
        $this->assertSame($this->requestId, $received[0]->alert['request_id']);
        $files = File::glob($this->temporaryStorage . '/logs/security-*.log');
        $this->assertCount(1, $files);
        $this->assertCount(1, file($files[0], FILE_SKIP_EMPTY_LINES));
        $this->assertStringContainsString($this->requestId, File::get($files[0]));
    }

    private function recordThreat(): void
    {
        $method = new \ReflectionMethod(SanitizeInputMiddleware::class, 'logThreat');
        $method->setAccessible(true);
        $method->invoke(new SanitizeInputMiddleware(), 'RATE_LIMIT', ['attempts' => 101, 'reason' => 'ua-secret']);
    }

    private function bindRequest(string $id): void
    {
        $request = Request::create('/f/path-secret?token=query-secret', 'POST', ['custom' => 'payload-secret'], [], [], [
            'REMOTE_ADDR' => '203.0.113.42', 'HTTP_USER_AGENT' => 'Test Browser ua-secret', 'HTTP_AUTHORIZATION' => 'Bearer auth-secret',
        ]);
        $request->attributes->set('request_id', $id);
        $request->setRouteResolver(fn () => (new Route('POST', 'f/{token}', fn () => null))->name('public.form.submit'));
        $this->app->instance('request', $request);
    }
}
