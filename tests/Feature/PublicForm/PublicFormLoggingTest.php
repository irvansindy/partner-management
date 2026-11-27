<?php

namespace Tests\Feature\PublicForm;

use App\Models\RequestLog;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class PublicFormLoggingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('request_logs', function (Blueprint $table) {
            $table->id();
            $table->string('type')->default('REQUEST');
            $table->ipAddress('ip')->nullable();
            $table->json('user_agent')->nullable();
            $table->string('url')->nullable();
            $table->json('extra')->nullable();
            $table->timestamp('time')->nullable();
            $table->uuid('request_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_type')->nullable();
            $table->string('method', 10)->nullable();
            $table->string('route_name')->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->unsignedBigInteger('response_size')->nullable();
            $table->timestamps();
        });
    }

    /** @test */
    public function a_rejected_public_form_request_is_logged_without_its_payload(): void
    {

        Route::post('/__logging/privacy', fn () => response()->json(['message' => 'validation failed'], 422));
        $request = Request::create('/__logging/privacy', 'POST', [
            '_token' => 'csrf-secret',
            'nik' => ['3201010101010001'],
            'contact_email' => ['person@example.com'],
            'account_number' => ['9876543210'],
        ], [], [], ['REMOTE_ADDR' => '203.0.113.42', 'HTTP_USER_AGENT' => 'QA Browser/1.0']);

        $response = $this->app->make(Kernel::class)->handle($request);

        $this->assertSame(422, $response->getStatusCode());
        $log = RequestLog::query()->sole();
        $encoded = $log->toJson();
        foreach (['csrf-secret', '3201010101010001', 'person@example.com', '9876543210', '203.0.113.42'] as $value) {
            $this->assertStringNotContainsString($value, $encoded);
        }
        $this->assertSame(422, $log->extra['status']);
        $this->assertSame(422, $log->status_code);
        $this->assertSame('public', $log->actor_type);
        $this->assertNotNull($log->request_id);
        $this->assertNotNull($log->duration_ms);
    }

    /** @test */
    public function an_exception_is_logged_as_the_final_server_error_without_its_details(): void
    {
        $original = new RuntimeException('sensitive internal failure');
        Route::post('/__logging/exception', fn () => throw $original);
        $request = Request::create('/__logging/exception', 'POST', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.42',
            'HTTP_USER_AGENT' => 'QA Browser/1.0',
        ]);

        $response = $this->app->make(Kernel::class)->handle($request);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame($original, $response->exception);

        $log = RequestLog::query()->sole();
        $this->assertSame(500, $log->status_code);
        $this->assertStringNotContainsString('sensitive internal failure', $log->toJson());
    }
}
