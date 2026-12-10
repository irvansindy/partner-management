<?php
namespace Tests\Feature;

use App\Http\Controllers\Admin\VendorEvaluationController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class VendorEvaluationStageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite', 'database.connections.sqlite.database'=>':memory:']);
        DB::purge('sqlite');
        Schema::create('vendor_rubrics', function (Blueprint $t) { $t->id(); $t->text('criteria'); });
        Schema::create('vendor_evaluation_forms', function (Blueprint $t) { $t->id(); $t->integer('rubric_id'); $t->integer('created_by')->default(1); $t->string('stage'); $t->timestamp('updated_at')->nullable(); });
        Schema::create('vendor_evaluation_reviews', function (Blueprint $t) {
            $t->id(); $t->integer('form_id'); $t->integer('user_id'); $t->string('stage'); $t->string('criteria_stage')->nullable();
            $t->string('decision')->nullable(); $t->text('answers')->nullable(); $t->timestamp('decided_at')->nullable();
        });
        DB::table('vendor_rubrics')->insert(['id'=>1, 'criteria'=>json_encode([
            ['stage'=>'unit','type'=>'narrative'], ['stage'=>'unit','type'=>'ratio'],
        ])]);
        DB::table('vendor_evaluation_forms')->insert(['id'=>1, 'rubric_id'=>1, 'stage'=>'step_1']);
        foreach ([['step_1',1], ['step_1',2], ['step_2',3], ['step_3',4], ['step_4',5]] as [$stage,$user]) {
            DB::table('vendor_evaluation_reviews')->insert(['form_id'=>1,'stage'=>$stage,'user_id'=>$user,'criteria_stage'=>'unit']);
        }
    }
    private function decide(int $user, string $decision = 'approved'): void
    {
        $request = Request::create('/', 'POST', ['decision'=>$decision,'answers'=>['Evidence',95]]);
        $request->setUserResolver(fn () => (new User())->forceFill(['id'=>$user]));
        (new VendorEvaluationController())->decide($request, 1);
    }
    public function test_all_reviewers_must_finish_before_dynamic_next_stage(): void
    {
        $this->decide(1);
        $this->assertSame('step_1', DB::table('vendor_evaluation_forms')->value('stage'));
        $this->decide(2);
        $this->assertSame('step_2', DB::table('vendor_evaluation_forms')->value('stage'));
        $this->decide(3); $this->decide(4); $this->decide(5);
        $this->assertSame('approved', DB::table('vendor_evaluation_forms')->value('stage'));
    }
    public function test_three_unit_reviewers_and_multiple_managers_must_all_approve(): void
    {
        DB::table('vendor_evaluation_reviews')->delete();
        foreach ([['step_1',1], ['step_1',2], ['step_1',3], ['step_2',4], ['step_2',5], ['step_3',6]] as [$stage,$user]) {
            DB::table('vendor_evaluation_reviews')->insert(['form_id'=>1,'stage'=>$stage,'user_id'=>$user,'criteria_stage'=>'unit']);
        }
        foreach ([1, 2] as $user) {
            $this->decide($user);
            $this->assertSame('step_1', DB::table('vendor_evaluation_forms')->value('stage'));
        }
        $this->decide(3);
        $this->assertSame('step_2', DB::table('vendor_evaluation_forms')->value('stage'));
        $this->decide(4);
        $this->assertSame('step_2', DB::table('vendor_evaluation_forms')->value('stage'));
        $this->decide(5);
        $this->assertSame('step_3', DB::table('vendor_evaluation_forms')->value('stage'));
        $this->decide(6);
        $this->assertSame('approved', DB::table('vendor_evaluation_forms')->value('stage'));
        $this->assertSame(6, DB::table('vendor_evaluation_reviews')->whereNotNull('answers')->count());
    }
    public function test_missing_assessment_does_not_approve_or_advance(): void
    {
        $request = Request::create('/', 'POST', ['decision'=>'approved']);
        $request->setUserResolver(fn () => (new User())->forceFill(['id'=>1]));
        try {
            (new VendorEvaluationController())->decide($request, 1);
            $this->fail('Missing assessments must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('answers.0', $exception->errors());
            $this->assertArrayHasKey('answers.1', $exception->errors());
        }
        $this->assertSame('step_1', DB::table('vendor_evaluation_forms')->value('stage'));
        $this->assertSame(0, DB::table('vendor_evaluation_reviews')->whereNotNull('decision')->count());
    }
    public function test_rejection_is_terminal(): void
    {
        $this->decide(1, 'rejected');
        $this->assertSame('rejected', DB::table('vendor_evaluation_forms')->value('stage'));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->decide(2);
    }
    public function test_unassigned_user_cannot_submit_assessment(): void
    {
        try {
            $this->decide(99);
            $this->fail('Unassigned users must not submit assessments.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame(0, DB::table('vendor_evaluation_reviews')->whereNotNull('decision')->count());
    }
    public function test_started_evaluation_cannot_be_edited(): void
    {
        $this->decide(1);
        $request = Request::create('/', 'PUT', ['vendor_id'=>1,'rubric_id'=>1,'period_start'=>'2026-01-01','period_end'=>'2026-12-31']);
        $actor = \Mockery::mock(User::class)->makePartial();
        $actor->forceFill(['id'=>1]);
        $actor->shouldReceive('can')->with('vendor-evaluation.create')->andReturn(true);
        $request->setUserResolver(fn () => $actor);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        (new VendorEvaluationController())->update($request, 1);
    }
    public function test_reviewer_cannot_edit_someone_elses_evaluation(): void
    {
        $request = Request::create('/', 'PUT', ['vendor_id'=>1,'rubric_id'=>1,'period_start'=>'2026-01-01','period_end'=>'2026-12-31']);
        $actor = \Mockery::mock(User::class)->makePartial();
        $actor->forceFill(['id'=>2]);
        $actor->shouldReceive('can')->with('vendor-evaluation.create')->andReturn(false);
        $request->setUserResolver(fn () => $actor);
        try {
            (new VendorEvaluationController())->update($request, 1);
            $this->fail('Only the creator may edit.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
    public function test_future_reviewer_cannot_act(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->decide(3);
    }
}
