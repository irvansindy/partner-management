<?php

namespace Tests\Feature;

use App\Models\RequestLog;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Event, File, Log, RateLimiter, Route, Schema};
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RequestTelemetryTest extends TestCase
{
    private string $temporaryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'app.debug' => false]);
        DB::purge('sqlite');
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
        $this->temporaryStorage = sys_get_temp_dir() . '/partner-request-telemetry-' . uniqid();
        File::makeDirectory($this->temporaryStorage . '/framework/views', 0755, true);
        File::makeDirectory($this->temporaryStorage . '/logs', 0755, true);
        $this->app->useStoragePath($this->temporaryStorage);
        config([
            'view.compiled' => $this->temporaryStorage . '/framework/views',
            'logging.default' => 'single',
            'logging.channels.single.path' => $this->temporaryStorage . '/logs/app.log',
            'logging.channels.security.path' => $this->temporaryStorage . '/logs/security.log',
        ]);
        Log::forgetChannel('single');
        Log::forgetChannel('security');
        Route::any('/__telemetry/status/{status}', function ($status) {
            if ((int) $status === 422) {
                throw ValidationException::withMessages(['name' => 'Required']);
            }
            if ((int) $status === 500) {
                throw new \RuntimeException('private-exception-detail');
            }
            if ((int) $status === 302) {
                return redirect('/');
            }
            if ((int) $status >= 400) {
                abort((int) $status);
            }
            return response('buffered response', (int) $status);
        })->name('telemetry.status');
        Route::get('/__telemetry/private', fn () => response('private'))->middleware('auth')->name('telemetry.private');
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

    /** @test @dataProvider finalStatuses */
    public function final_kernel_responses_have_exactly_one_matching_telemetry_record(int $status): void
    {
        $path = '/__telemetry/status/' . $status;
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_USER_AGENT' => 'Test Browser ua-secret'];
        $method = 'GET';
        if ($status === 401) {
            $path = '/__telemetry/private';
        } elseif ($status === 404) {
            $path = '/__telemetry/missing';
        } elseif ($status === 400) {
            $server['HTTP_X_INVALID'] = "synthetic\tvalue";
        } elseif ($status === 413) {
            $this->app->instance(ValidatePostSize::class, new class extends ValidatePostSize {
                protected function getPostMaxSize() { return 100; }
            });
            $method = 'POST';
            $server['CONTENT_LENGTH'] = 101;
        } elseif ($status === 415) {
            $method = 'POST';
            $server['CONTENT_TYPE'] = 'text/plain';
        } elseif ($status === 429) {
            for ($i = 0; $i < 100; ++$i) {
                RateLimiter::hit('global:127.0.0.1', 60);
            }
        } elseif ($status === 503) {
            File::put($this->temporaryStorage . '/framework/down', json_encode(['status' => 503, 'retry' => 30]));
        }
        $request = Request::create($path . '?token=query-secret', $method, ['password' => 'payload-secret'], [], [], $server);
        $response = $this->app->make(Kernel::class)->handle($request);

        $this->assertSame($status, $response->getStatusCode());
        $log = RequestLog::query()->sole();
        $this->assertSame($status, $log->status_code);
        $this->assertSame($response->headers->get('X-Request-ID'), $log->request_id);
        $this->assertTrue(\Illuminate\Support\Str::isUuid($log->request_id));
        $this->assertSame($method, $log->method);
        $this->assertSame('public', $log->actor_type);
        $this->assertNotNull($log->duration_ms);
        $this->assertGreaterThanOrEqual(0, $log->duration_ms);
        $this->assertSame(strlen($response->getContent()), $log->response_size);
        foreach (['query-secret', 'payload-secret', 'ua-secret', 'private-exception-detail'] as $secret) {
            $this->assertStringNotContainsString($secret, $log->toJson());
        }
        if ($status === 429) {
            $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        }
        if (in_array($status, [400, 413, 415, 429, 503], true)) {
            $this->assertNull($log->route_name);
        }
    }

    public static function finalStatuses(): array
    {
        return array_map(fn ($status) => [$status], [200, 302, 400, 401, 403, 404, 413, 415, 422, 429, 500, 503]);
    }

    /** @test */
    public function early_user_agent_rejection_and_rendered_html_errors_are_recorded(): void
    {
        $response = $this->get('/__telemetry/status/200', ['User-Agent' => 'scanner ua-secret', 'Accept' => 'text/html']);
        $response->assertStatus(403);
        $log = RequestLog::query()->sole();
        $this->assertSame(403, $log->status_code);
        $this->assertNull($log->route_name);
        $this->assertSame(strlen($response->getContent()), $log->response_size);
        $this->assertStringContainsString('text/html', $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('ua-secret', $log->toJson());
    }

    /** @test */
    public function actor_and_correlation_do_not_leak_into_the_next_request_or_outside_logs(): void
    {
        $inside = [];
        $outside = [];
        Log::listen(function ($event) use (&$inside, &$outside) {
            if ($event->message === 'inside telemetry request') $inside[] = $event->context;
            if ($event->message === 'outside telemetry request') $outside[] = $event->context;
        });
        Log::withContext(['component' => 'telemetry-test']);
        Route::get('/__telemetry/context', function () {
            Log::info('inside telemetry request');
            return response('ok');
        })->name('telemetry.context');
        $this->actingAs(new User(['id' => 17, 'name' => 'Test Actor']));
        $first = $this->get('/__telemetry/context', ['User-Agent' => 'Test Browser']);
        Log::info('outside telemetry request');
        Auth::forgetGuards();
        $second = $this->get('/__telemetry/context', ['User-Agent' => 'Test Browser']);
        Log::info('outside telemetry request');

        $logs = RequestLog::orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame('17', (string) $logs[0]->user_id);
        $this->assertSame('user', $logs[0]->actor_type);
        $this->assertNull($logs[1]->user_id);
        $this->assertSame('public', $logs[1]->actor_type);
        $this->assertNotSame($logs[0]->request_id, $logs[1]->request_id);
        $this->assertSame($first->headers->get('X-Request-ID'), $inside[0]['request_id']);
        $this->assertSame($second->headers->get('X-Request-ID'), $inside[1]['request_id']);
        foreach ($outside as $context) {
            $this->assertNull($context['request_id'] ?? null);
            $this->assertSame('telemetry-test', $context['component']);
        }
    }

    /** @test */
    public function duplicate_handled_events_do_not_duplicate_rows_and_reused_requests_can_be_logged_again(): void
    {
        $request = Request::create('/__telemetry/status/200', 'GET', [], [], [], ['HTTP_USER_AGENT' => 'Test Browser']);
        foreach (['066f7f8a-97f2-4a8f-8ad2-d716738e158f', '166f7f8a-97f2-4a8f-8ad2-d716738e158f'] as $id) {
            $request->headers->set('X-Request-ID', $id);
            $response = $this->app->make(Kernel::class)->handle($request);
            Event::dispatch(new RequestHandled($request, $response));
        }
        $this->assertSame(2, RequestLog::count());
        $this->assertSame(2, RequestLog::distinct()->count('request_id'));
    }

    /** @test */
    public function streamed_content_is_not_executed_or_measured_as_zero(): void
    {
        $executed = false;
        Route::get('/__telemetry/stream', function () use (&$executed) {
            return response()->stream(function () use (&$executed) {
                $executed = true;
                echo 'streamed-secret';
            });
        });
        $this->get('/__telemetry/stream', ['User-Agent' => 'Test Browser'])->assertOk();
        $this->assertFalse($executed);
        $log = RequestLog::query()->sole();
        $this->assertNull($log->response_size);
        $this->assertSame('unknown', $log->extra['response_size_source']);
    }

    /** @test */
    public function cors_preflight_is_logged_even_when_the_router_is_not_reached(): void
    {
        config([
            'cors.paths' => ['__telemetry/*'],
            'cors.allowed_origins' => ['https://example.test'],
            'cors.allowed_methods' => ['*'],
            'cors.allowed_headers' => ['*'],
        ]);
        $response = $this->call('OPTIONS', '/__telemetry/status/200', [], [], [], [
            'HTTP_ORIGIN' => 'https://example.test',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_USER_AGENT' => 'Test Browser',
        ]);
        $response->assertStatus(204);
        $log = RequestLog::query()->sole();
        $this->assertSame('OPTIONS', $log->method);
        $this->assertNull($log->route_name);
        $this->assertSame(204, $log->status_code);
        $this->assertSame(0, $log->response_size);
        $this->assertSame($response->headers->get('X-Request-ID'), $log->request_id);
    }

    /** @test */
    public function invalid_inbound_id_is_replaced_on_an_error_response_without_leaking_it(): void
    {
        $response = $this->getJson('/__telemetry/status/403', [
            'User-Agent' => 'Test Browser', 'X-Request-ID' => 'invalid-credential-secret',
        ]);
        $response->assertStatus(403);
        $log = RequestLog::query()->sole();
        $this->assertTrue(\Illuminate\Support\Str::isUuid($log->request_id));
        $this->assertSame($response->headers->get('X-Request-ID'), $log->request_id);
        $this->assertStringNotContainsString('invalid-credential-secret', $log->toJson());
    }

    /** @test */
    public function an_additional_sanitizer_on_the_route_does_not_duplicate_telemetry(): void
    {
        Route::get('/__telemetry/sanitize-twice', fn () => response('ok'))
            ->middleware('sanitize.input')->name('telemetry.sanitize-twice');
        $this->get('/__telemetry/sanitize-twice', ['User-Agent' => 'Test Browser'])->assertOk();
        $this->assertSame('telemetry.sanitize-twice', RequestLog::query()->sole()->route_name);
    }

    /** @test @dataProvider fileAndEmptyResponses */
    public function body_size_uses_prepared_response_semantics(string $kind, int $expected, string $source): void
    {
        $file = $this->temporaryStorage . '/download.bin';
        File::put($file, '0123456789abcdef');
        Route::get('/__telemetry/body', function () use ($file, $kind) {
            return $kind === 'file' || $kind === 'range'
                ? response()->file($file)
                : response('content should be removed', (int) $kind);
        });
        $headers = ['User-Agent' => 'Test Browser'];
        if ($kind === 'range') $headers['Range'] = 'bytes=0-3';
        $response = $kind === 'head'
            ? $this->call('HEAD', '/__telemetry/status/200', [], [], [], ['HTTP_USER_AGENT' => 'Test Browser'])
            : $this->get('/__telemetry/body', $headers);
        $this->assertLessThan(400, $response->getStatusCode());
        $log = RequestLog::query()->sole();
        $this->assertSame($expected, $log->response_size);
        $this->assertSame($source, $log->extra['response_size_source']);
    }

    public static function fileAndEmptyResponses(): array
    {
        return [['file', 16, 'content_length'], ['range', 4, 'content_length'], ['head', 0, 'empty'], ['204', 0, 'empty'], ['304', 0, 'empty']];
    }
}
