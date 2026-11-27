<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use App\Services\MenuService;
use Tests\TestCase;

class ObservabilityConsoleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->mock(MenuService::class, fn ($mock) => $mock->shouldReceive('getAccessibleMenus')->andReturn(collect()));

        Schema::create('request_logs', function (Blueprint $table) {
            $table->id();
            foreach (['type', 'ip', 'user_agent', 'url', 'request_id', 'actor_type', 'method', 'route_name'] as $column) $table->text($column)->nullable();
            foreach (['extra'] as $column) $table->json($column)->nullable();
            foreach (['user_id', 'status_code', 'duration_ms', 'response_size'] as $column) $table->unsignedBigInteger($column)->nullable();
            $table->timestamp('time')->nullable();
            $table->timestamps();
        });
    }

    private function actor(string $role): User
    {
        $user = (new User())->forceFill(['id' => 1, 'name' => 'Observer', 'email' => 'observer@example.test']);
        $assignedRole = (new Role())->forceFill(['name' => $role, 'guard_name' => 'web']);
        $assignedRole->setRelation('permissions', collect());
        $user->setRelation('roles', collect([$assignedRole]));
        return $user;
    }

    public function test_console_requires_authentication_and_super_admin_role(): void
    {
        $this->get('/admin/observability')->assertRedirect('/login');

        $this->actingAs($this->actor('admin'))->get('/admin/observability')->assertForbidden();

        $this->actingAs($this->actor('super-admin'))->get('/admin/observability')->assertOk();
    }

    public function test_unknown_source_falls_back_to_requests_and_unsafe_request_fields_are_hidden(): void
    {
        DB::table('request_logs')->insert([
            'type' => 'REQUEST', 'ip' => '203.0.113.44', 'user_agent' => json_encode(['agent' => 'ua-private-marker']),
            'url' => 'https://private.example.test/path?password=url-private-marker', 'request_id' => 'req-safe-123',
            'actor_type' => 'public', 'method' => 'GET', 'route_name' => 'dashboard', 'status_code' => 200,
            'duration_ms' => 14, 'response_size' => 128, 'time' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->actor('super-admin'))->get('/admin/observability?source=unknown')->assertOk()->assertSee('dashboard');
        $response = $this->getJson('/admin/observability/data?source=unknown&draw=1&start=0&length=25');

        $response->assertOk()->assertJsonPath('draw', 1);
        $this->assertStringContainsString('req-safe-123', $response->getContent());
        $this->assertStringContainsString('dashboard', $response->getContent());
        $response->assertDontSee('203.0.113.44')->assertDontSee('ua-private-marker')->assertDontSee('url-private-marker');
    }

    public function test_reversed_or_overlong_date_range_is_rejected(): void
    {
        $this->actingAs($this->actor('super-admin'))
            ->get('/admin/observability?from=2026-01-10&to=2026-01-01')
            ->assertSessionHasErrors('to');

        $this->actingAs($this->actor('super-admin'))
            ->get('/admin/observability?from=2026-01-01&to=2026-01-31')
            ->assertOk();

        $this->actingAs($this->actor('super-admin'))
            ->get('/admin/observability?from=2026-01-01')
            ->assertSessionHasErrors('to');

        $this->actingAs($this->actor('super-admin'))
            ->get('/admin/observability?from=2026-01-01&to=2026-02-02')
            ->assertSessionHasErrors('to');
    }

    public function test_menu_service_only_adds_observability_for_super_admin(): void
    {
        Schema::create('menus', function (Blueprint $table) {
            $table->id(); $table->boolean('is_active')->default(true); $table->integer('order')->default(1);
            $table->integer('parent_id')->nullable(); $table->string('name_text'); $table->string('url_name')->nullable();
            $table->string('icon')->nullable(); $table->string('can_permission')->nullable(); $table->timestamps();
        });
        $menuService = new MenuService();

        Auth::login($this->actor('admin'));
        $this->assertFalse($menuService->getAccessibleMenus()->contains('id', 'observability'));
        Auth::login($this->actor('super-admin'));
        $this->assertTrue($menuService->getAccessibleMenus()->contains('id', 'observability'));
    }

    public function test_all_sources_render_with_safe_allowlisted_content(): void
    {
        $this->createSourceTables();
        DB::table('audit_events')->insert([
            'request_id' => 'audit-request-1', 'user_id' => 1, 'actor_type' => 'user', 'event' => 'company.updated',
            'action' => 'updated', 'model_type' => 'Company', 'model_id' => 9, 'metadata' => json_encode(['safe' => 'visible', 'password' => 'audit-secret']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('audit_event_changes')->insert([
            'audit_event_id' => 1, 'field' => 'account_number', 'old_value' => json_encode('old-secret'),
            'new_value' => json_encode('new-secret'), 'sensitive' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('operation_runs')->insert([
            'request_id' => 'operation-request-1', 'user_id' => 1, 'actor_type' => 'user', 'operation' => 'regions.import', 'status' => 'completed',
            'stats' => json_encode(['inserted' => 4]), 'metadata' => json_encode(['password' => 'operation-secret']),
            'started_at' => now(), 'finished_at' => now(), 'duration_ms' => 25, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('blocked_requests')->insert([
            'type' => 'RATE_LIMIT', 'ip' => '198.51.100.8', 'user_agent' => json_encode(['agent' => 'blocked-ua-secret']),
            'url' => 'https://private.test/blocked-url-secret', 'extra' => json_encode([
                'request_id' => 'security-request-1', 'route' => 'public.submit', 'method' => 'POST', 'ip_hash' => str_repeat('a', 64),
                'reason' => 'Request rate limit exceeded', 'attempts' => 10, 'credential' => 'blocked-secret',
            ]), 'time' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('master_activity_logs')->insert([
            'user_id' => 1, 'action' => json_encode(['action' => 'import.started']), 'request_id' => 'activity-request-master',
            'actor_type' => 'user', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('activity_logs')->insert([
            'master_activity_log_id' => 1, 'user_id' => 1, 'action' => 'updated', 'description' => 'free-description-secret',
            'model_type' => 'Company', 'model_id' => 9, 'data' => json_encode(['api_key' => 'activity-secret', 'name' => 'Safe name']),
            'ip_address' => '192.0.2.9', 'request_id' => 'activity-request-legacy', 'actor_type' => 'user', 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([
            'audit' => ['audit-request-1', 'REDACTED'],
            'operations' => ['operation-request-1', 'REDACTED'],
            'security' => ['security-request-1', str_repeat('a', 64)],
            'activity' => ['activity-request-legacy', 'REDACTED'],
        ] as $source => [$visible, $redaction]) {
            $response = $this->actingAs($this->actor('super-admin'))->getJson('/admin/observability/data?source='.$source.'&draw=1&start=0&length=25');
            $response->assertOk()->assertJsonPath('draw', 1);
            $this->assertStringContainsString($visible, $response->getContent(), 'Expected data in source: '.$source);
            $this->assertStringContainsString($redaction, $response->getContent(), 'Expected sanitized data in source: '.$source);
            if ($source === 'audit') $response->assertDontSee('audit-secret')->assertDontSee('old-secret')->assertDontSee('new-secret');
            if ($source === 'operations') $response->assertDontSee('operation-secret');
            if ($source === 'security') $response->assertDontSee('blocked-secret')->assertDontSee('198.51.100.8')->assertDontSee('blocked-ua-secret')->assertDontSee('blocked-url-secret');
            if ($source === 'activity') $response->assertDontSee('free-description-secret')->assertDontSee('activity-secret')->assertDontSee('192.0.2.9');
        }
    }

    public function test_missing_observability_table_shows_unavailable_state(): void
    {
        $response = $this->actingAs($this->actor('super-admin'))->get('/admin/observability?source=audit');
        $response->assertOk()->assertSee(__('observability.unavailable'));
    }

    public function test_console_copy_follows_the_active_locale(): void
    {
        $this->actingAs($this->actor('super-admin'))
            ->withSession(['locale' => 'en'])
            ->get('/admin/observability')
            ->assertOk()->assertSee('System Observability')->assertSee('Requests')->assertSee('From date');
    }

    public function test_empty_source_has_a_clear_empty_state(): void
    {
        $this->actingAs($this->actor('super-admin'))
            ->getJson('/admin/observability/data?source=requests&draw=1&start=0&length=25')
            ->assertOk()->assertJsonPath('recordsFiltered', 0)->assertJsonPath('data', []);
    }

    public function test_default_view_uses_a_bounded_31_day_window(): void
    {
        DB::table('request_logs')->insert([
            'type' => 'REQUEST', 'request_id' => 'old-history-marker', 'method' => 'GET', 'route_name' => 'reports.index',
            'status_code' => 200, 'time' => '2020-01-01 00:00:00', 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00',
        ]);

        $response = $this->actingAs($this->actor('super-admin'))->get('/admin/observability');

        $response->assertOk()->assertDontSee('old-history-marker');
        $this->assertSame(now()->subDays(30)->toDateString(), $response->viewData('filters')['from']);
        $this->assertSame(now()->toDateString(), $response->viewData('filters')['to']);
    }

    public function test_requests_are_limited_to_25_rows_and_keep_filters_in_pagination(): void
    {
        for ($id = 1; $id <= 26; $id++) {
            DB::table('request_logs')->insert([
                'type' => 'REQUEST', 'request_id' => 'page-row-'.$id, 'method' => 'GET', 'route_name' => 'reports.index',
                'status_code' => 200, 'time' => '2026-11-15 12:00:00', 'created_at' => '2026-11-15 12:00:00', 'updated_at' => '2026-11-15 12:00:00',
            ]);
        }

        $response = $this->actingAs($this->actor('super-admin'))
            ->getJson('/admin/observability/data?source=requests&status=200&from=2026-11-01&to=2026-11-30&draw=2&start=0&length=25');

        $response->assertOk()->assertJsonPath('draw', 2)->assertJsonPath('recordsTotal', 26)->assertJsonPath('recordsFiltered', 26);
        $this->assertStringContainsString('page-row-26', $response->getContent());
        $this->assertStringNotContainsString('page-row-1"', $response->getContent());
        $this->getJson('/admin/observability/data?source=requests&status=200&from=2026-11-01&to=2026-11-30&draw=3&start=25&length=25')
            ->assertOk()->assertJsonPath('recordsTotal', 26)->assertJsonPath('recordsFiltered', 26)->assertJsonCount(1, 'data');
        $this->getJson('/admin/observability/data?source=requests&status=200&from=2026-11-01&to=2026-11-30&draw=4&start=0&length=25&order[0][column]=1&order[0][dir]=asc')
            ->assertOk()->assertJsonPath('data.0.1', 'page-row-1');
    }

    public function test_security_request_id_filter_matches_allowlisted_extra_value(): void
    {
        $this->createSourceTables();
        DB::table('blocked_requests')->insert([
            'type' => 'RATE_LIMIT', 'extra' => json_encode(['request_id' => 'target-request', 'reason' => 'safe']), 'time' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('blocked_requests')->insert([
            'type' => 'RATE_LIMIT', 'extra' => json_encode(['request_id' => 'other-request', 'reason' => 'safe']), 'time' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->actor('super-admin'))
            ->getJson('/admin/observability/data?source=security&request_id=target-request&draw=1&start=0&length=25')
            ->assertOk()->assertSee('target-request')->assertDontSee('other-request');
    }

    private function createSourceTables(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->id(); $table->string('request_id')->nullable(); $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_type')->nullable(); $table->string('event')->nullable(); $table->string('action')->nullable();
            $table->string('model_type')->nullable(); $table->unsignedBigInteger('model_id')->nullable();
            $table->string('route')->nullable(); $table->string('method')->nullable(); $table->json('metadata')->nullable(); $table->timestamps();
        });
        Schema::create('audit_event_changes', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('audit_event_id'); $table->string('field'); $table->json('old_value')->nullable();
            $table->json('new_value')->nullable(); $table->boolean('sensitive')->default(false); $table->timestamps();
        });
        Schema::create('operation_runs', function (Blueprint $table) {
            $table->id(); $table->string('request_id')->nullable(); $table->unsignedBigInteger('user_id')->nullable(); $table->string('actor_type')->nullable();
            $table->string('operation'); $table->string('status'); $table->json('stats')->nullable(); $table->json('metadata')->nullable();
            $table->timestamp('started_at')->nullable(); $table->timestamp('finished_at')->nullable(); $table->unsignedBigInteger('duration_ms')->nullable(); $table->timestamps();
        });
        Schema::create('blocked_requests', function (Blueprint $table) {
            $table->id(); $table->string('type'); $table->string('ip')->nullable(); $table->json('user_agent')->nullable();
            $table->string('url')->nullable(); $table->json('extra')->nullable(); $table->timestamp('time')->nullable(); $table->timestamps();
        });
        Schema::create('master_activity_logs', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable(); $table->json('action')->nullable();
            $table->string('request_id')->nullable(); $table->string('actor_type')->nullable(); $table->timestamps();
        });
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('master_activity_log_id')->nullable(); $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action')->nullable(); $table->text('description')->nullable(); $table->string('model_type')->nullable();
            $table->unsignedBigInteger('model_id')->nullable(); $table->json('data')->nullable(); $table->string('ip_address')->nullable();
            $table->string('request_id')->nullable(); $table->string('actor_type')->nullable(); $table->timestamps();
        });
    }
}
