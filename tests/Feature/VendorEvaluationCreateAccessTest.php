<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class VendorEvaluationCreateAccessTest extends TestCase
{
    /** @dataProvider roles */
    public function test_only_purchasing_super_user_can_write(bool $purchasing, string $role, bool $write): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isPurchasing')->andReturn($purchasing);
        $user->shouldReceive('hasRole')->with('super-user')->andReturn($role === 'super-user');
        $user->shouldReceive('checkPermissionTo')->andReturn(true);
        $this->assertSame($purchasing, Gate::forUser($user)->allows('vendor-evaluation.view'));
        foreach (['vendor-evaluation.create','vendor-evaluation-template.manage'] as $ability) {
            $this->assertSame($write, Gate::forUser($user)->allows($ability));
        }
    }
    public static function roles(): array
    {
        return [[true,'super-user',true],[true,'admin',false],[false,'super-user',false],[false,'super-admin',false],[true,'super-admin',false]];
    }
    public function test_purchasing_department_or_division_matches_exact_name(): void
    {
        $user = new User();
        $user->setRelation('division',(object)['name'=>'ICT']);
        $user->setRelation('dept',(object)['name'=>' purchasing ']);
        $this->assertTrue($user->isPurchasing());
        $user->setRelation('dept',(object)['name'=>'Not Purchasing']);
        $this->assertFalse($user->isPurchasing());
        $user->setRelation('division',(object)['name'=>'PURCHASING']);
        $this->assertTrue($user->isPurchasing());
    }
}
