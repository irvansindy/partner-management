<?php

namespace Tests\Feature;

use App\Events\SecurityAlertEvent;
use App\Http\Middleware\SanitizeInputMiddleware;
use App\Models\BlockedRequest;
use App\Models\Notifications;
use App\Support\SecurityLogSanitizer;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Event, File, Log, RateLimiter, Route, Schema};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class ObservabilityResilienceTest extends TestCase
{
    private string $temporaryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'broadcasting.default' => 'null']);
        DB::purge('sqlite');
        $this->temporaryStorage = sys_get_temp_dir() . '/partner-observability-resilience-' . uniqid();
        File::makeDirectory($this->temporaryStorage . '/logs', 0755, true);
        $this->app->useStoragePath($this->temporaryStorage);
        require_once database_path('migrations/2025_07_22_155344_create_blocked_requests_table.php');
        require_once database_path('migrations/2025_07_22_155337_create_notifications_table.php');
        (new \CreateBlockedRequestsTable())->up();
        Schema::table('blocked_requests', fn (Blueprint $table) => $table->timestamp('time')->nullable());
        (new \CreateNotificationsTable())->up();
    }

    protected function tearDown(): void
    {
        try {
            File::deleteDirectory($this->temporaryStorage);
        } finally {
            parent::tearDown();
        }
    }

    /** @test @dataProvider failingSecuritySinks */
    public function a_failed_security_sink_and_fallback_do_not_mask_rejection_or_skip_other_sinks(string $sink): void
    {
        $request = Request::create('/f/synthetic-token', 'GET', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.42', 'HTTP_USER_AGENT' => 'scanner',
        ]);
        $this->app->instance('request', $request);
        $dispatched = 0;
        Event::listen(SecurityAlertEvent::class, function () use (&$dispatched, $sink) {
            ++$dispatched;
            if (in_array($sink, ['event', 'all'], true)) {
                throw new \RuntimeException('event subscriber unavailable');
            }
        });
        if (in_array($sink, ['database', 'all'], true)) {
            Schema::drop('blocked_requests');
        }
        if (in_array($sink, ['notification', 'all'], true)) {
            Schema::drop('notifications');
        }
        if ($sink === 'context') {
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
        }
        if (in_array($sink, ['file', 'all'], true)) {
            Log::shouldReceive('channel')->with('security')->once()->andThrow(new \RuntimeException('file unavailable'));
        } else {
            $file = \Mockery::mock();
            $file->shouldReceive('warning')->once();
            Log::shouldReceive('channel')->with('security')->once()->andReturn($file);
        }
        Log::shouldReceive('warning')->times($sink === 'all' ? 4 : 1)->andThrow(new \RuntimeException('fallback unavailable'));

        try {
            (new SanitizeInputMiddleware())->handle($request, function () {
                $this->fail('Blocked request must not reach the controller.');
            });
            $this->fail('Expected the original HTTP rejection.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        if (!in_array($sink, ['database', 'all'], true)) {
            $this->assertSame(1, BlockedRequest::count());
        }
        if (!in_array($sink, ['notification', 'all'], true)) {
            $this->assertSame(1, Notifications::count());
        }
        $this->assertSame(1, $dispatched);
    }

    public static function failingSecuritySinks(): array
    {
        return array_map(fn ($sink) => [$sink], ['context', 'database', 'file', 'notification', 'event', 'all']);
    }

    /** @test */
    public function rate_limit_status_and_retry_header_survive_complete_security_logging_failure(): void
    {
        $request = Request::create('/f/token', 'GET', [], [], [], ['HTTP_USER_AGENT' => 'Test Browser']);
        $this->app->instance('request', $request);
        RateLimiter::shouldReceive('tooManyAttempts')->once()->andReturn(true);
        RateLimiter::shouldReceive('attempts')->once()->andReturn(101);
        RateLimiter::shouldReceive('availableIn')->once()->andReturn(42);
        Schema::drop('blocked_requests');
        Schema::drop('notifications');
        Event::listen(SecurityAlertEvent::class, fn () => throw new \RuntimeException('event subscriber unavailable'));
        Log::shouldReceive('channel')->once()->andThrow(new \RuntimeException('file unavailable'));
        Log::shouldReceive('warning')->times(4)->andThrow(new \RuntimeException('fallback unavailable'));

        try {
            (new SanitizeInputMiddleware())->handle($request, fn () => $this->fail('Rate limited request reached controller.'));
            $this->fail('Expected rate limit rejection.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(429, $error->getStatusCode());
            $this->assertSame(42, $error->getHeaders()['Retry-After']);
        }
    }

    /** @test @dataProvider telemetryFailures */
    public function telemetry_failure_preserves_business_response_or_exception(string $failure, string $outcome): void
    {
        $request = Request::create('/__telemetry/resilience', 'POST', [], [], [], [
            'HTTP_USER_AGENT' => 'Test Browser', 'HTTP_ACCEPT' => 'application/json',
        ]);
        $this->app->instance('request', $request);
        if ($failure === 'context') {
            $sanitizer = \Mockery::mock(SecurityLogSanitizer::class);
            $sanitizer->shouldReceive('requestMetadata')->once()->andThrow(new \RuntimeException('context unavailable'));
            $this->app->instance(SecurityLogSanitizer::class, $sanitizer);
        }
        // request_logs is intentionally absent for the database failure case.
        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('fallback unavailable'));
        Log::shouldReceive('withContext')->twice();
        $this->app->make(ExceptionHandler::class)->reportable(fn (\RuntimeException $error) => false);
        $originalError = new \RuntimeException('business exception');
        $status = $outcome === 'validation' ? 422 : 201;
        $next = fn () => $outcome === 'exception' ? throw $originalError : response('business response', $status);

        Route::post('/__telemetry/resilience', $next);
        $response = $this->app->make(Kernel::class)->handle($request);
        if ($outcome === 'exception') {
            $this->assertSame(500, $response->getStatusCode());
            $this->assertSame($originalError, $response->exception);
        } else {
            $this->assertSame($status, $response->getStatusCode());
            $this->assertSame('business response', $response->getContent());
        }
    }

    public static function telemetryFailures(): array
    {
        $cases = [];
        foreach (['context', 'database'] as $failure) {
            foreach (['success', 'validation', 'exception'] as $outcome) {
                $cases["$failure $outcome"] = [$failure, $outcome];
            }
        }
        return $cases;
    }
}
