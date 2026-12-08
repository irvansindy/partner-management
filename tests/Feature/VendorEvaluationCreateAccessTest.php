<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class VendorEvaluationCreateAccessTest extends TestCase
{
    public function test_super_admin_can_create_without_explicit_permission(): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasRole')->with('super-admin')->andReturn(true);
        $user->shouldReceive('checkPermissionTo')->andReturn(false);
        $this->assertTrue(Gate::forUser($user)->allows('vendor-evaluation.create'));
        $this->assertFalse(Gate::forUser($user)->allows('unrelated.permission'));
    }
    public function test_regular_user_without_permission_cannot_create(): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasRole')->with('super-admin')->andReturn(false);
        $user->shouldReceive('checkPermissionTo')->andReturn(false);
        $this->assertFalse(Gate::forUser($user)->allows('vendor-evaluation.create'));
    }
}
