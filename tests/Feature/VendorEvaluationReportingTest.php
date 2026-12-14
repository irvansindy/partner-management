<?php
namespace Tests\Feature;

use App\Http\Controllers\Admin\VendorEvaluationReportController;
use App\Services\VendorEvaluationReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class VendorEvaluationReportingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']);
        DB::purge('sqlite');
        Schema::create('company_informations',function(Blueprint $t){$t->id();$t->string('name');$t->string('type');});
        Schema::create('users',function(Blueprint $t){$t->id();$t->string('name');$t->integer('division_id')->nullable();$t->integer('department_id')->nullable();});
        foreach (['master_offices','master_departments','master_divisions'] as $table) Schema::create($table,function(Blueprint $t){$t->id();$t->string('name');});
        Schema::create('vendor_rubrics',function(Blueprint $t){$t->id();$t->string('name');$t->integer('version');$t->string('area');$t->integer('office_id')->nullable();$t->integer('department_id')->nullable();$t->string('department_name')->nullable();$t->string('kind');$t->text('criteria');$t->text('scoring_policy')->nullable();});
        Schema::create('vendor_evaluation_forms',function(Blueprint $t){$t->id();$t->integer('vendor_id');$t->integer('rubric_id');$t->string('stage');$t->date('period_start');$t->date('period_end');$t->boolean('is_simulation')->default(false);});
        Schema::create('vendor_evaluation_reviews',function(Blueprint $t){$t->id();$t->integer('form_id');$t->integer('user_id');$t->string('stage');$t->text('answers');$t->string('decision');$t->timestamp('decided_at')->nullable();});
        DB::table('users')->insert(['id'=>1,'name'=>'Reviewer']);
        foreach(range(1,3) as $id) DB::table('company_informations')->insert(['id'=>$id,'name'=>'Vendor '.$id,'type'=>'vendor']);
        foreach(range(1,3) as $id) DB::table('vendor_rubrics')->insert([
            'id'=>$id,'name'=>'Template','version'=>$id,'area'=>'Factory','kind'=>'goods',
            'criteria'=>json_encode([['title'=>'Delivery','stage'=>'step_1','type'=>'rating','weight'=>1]]),
            'scoring_policy'=>$id === 3 ? null : json_encode(['excellent'=>90,'good'=>75,'fair'=>60]),
        ]);
        $this->form(1,1,1,5); $this->form(2,2,1,4); $this->form(3,3,1,4);
        $this->form(4,2,2,1); $this->form(5,2,3,5);
        $this->form(6,1,1,5,'rejected'); $this->form(7,1,1,5,'step_1');
    }

    private function form(int $id,int $vendor,int $rubric,int $rating,string $stage='approved'): void
    {
        DB::table('vendor_evaluation_forms')->insert(['id'=>$id,'vendor_id'=>$vendor,'rubric_id'=>$rubric,'stage'=>$stage,'period_start'=>'2026-01-01','period_end'=>'2026-12-31']);
        DB::table('vendor_evaluation_reviews')->insert(['form_id'=>$id,'user_id'=>1,'stage'=>'step_1','answers'=>json_encode([$rating]),'decision'=>'approved']);
    }

    public function test_report_filters_by_master_office_and_department(): void
    {
        DB::table('master_offices')->insert(['id'=>1,'name'=>'Cimanggis']);
        DB::table('master_departments')->insert(['id'=>1,'name'=>'Purchasing']);
        DB::table('vendor_rubrics')->where('id',1)->update(['office_id'=>1,'department_id'=>1]);
        $controller = new VendorEvaluationReportController();
        $request = Request::create('/', 'GET', ['office_id'=>1,'department_id'=>1]);
        $results = $controller->index($request,new VendorEvaluationReport())->getData()['results'];
        $this->assertCount(3, $results);
        $this->assertEquals([1], $results->pluck('rubric_id')->unique()->values()->all());
    }

    public function test_rankings_are_isolated_and_ties_keep_the_same_rank(): void
    {
        $data = (new VendorEvaluationReportController())->index(Request::create('/'),new VendorEvaluationReport())->getData();
        $rows = $data['results']->keyBy('id');
        $this->assertCount(5,$rows);
        $this->assertSame(1,$rows[1]->rank);
        $this->assertSame(2,$rows[2]->rank);
        $this->assertSame(2,$rows[3]->rank);
        $this->assertSame(1,$rows[4]->rank);
        $this->assertNull($rows[5]->result['score']);
    }

    public function test_simulations_are_separate_from_real_reports_and_dashboard(): void
    {
        DB::table('vendor_evaluation_forms')->where('id',1)->update(['is_simulation'=>true]);
        $controller = new VendorEvaluationReportController();
        $real = $controller->index(Request::create('/'),new VendorEvaluationReport())->getData()['results'];
        $this->assertFalse($real->contains('id',1));
        $simulation = $controller->index(Request::create('/','GET',['simulation'=>'1']),new VendorEvaluationReport())->getData()['results'];
        $this->assertSame([1],$simulation->pluck('id')->all());
        $dashboard = (new \App\Services\VendorEvaluationDashboard())->summary();
        $this->assertSame(2,$dashboard['count']);
        $this->assertSame(4,$dashboard['final_count']);
        $this->assertSame(3,$dashboard['scored_count']);
        $this->assertSame(1,$dashboard['unscored_count']);
        $html = view('admin.rubrics.dashboard_summary',['vendorEvaluationSummary'=>$dashboard])->render();
        $this->assertStringContainsString(__('evaluation.unscored_evaluations'),$html);
        $this->assertStringContainsString('evaluation-category-good',$html);
    }

    public function test_vendor_filter_does_not_promote_rank_and_duplicate_uses_latest(): void
    {
        $this->form(8,2,1,3);
        $data = (new VendorEvaluationReportController())->index(Request::create('/','GET',['vendor_id'=>2]),new VendorEvaluationReport())->getData();
        $rows = $data['results']->keyBy('id');
        $this->assertFalse($rows->has(2));
        $this->assertSame(3,$rows[8]->rank);
    }

    public function test_report_renders_answers_and_pdf_download(): void
    {
        $controller = new VendorEvaluationReportController();
        $html = $controller->show(Request::create('/'),1,new VendorEvaluationReport())->render();
        $this->assertStringContainsString('Reviewer',$html);
        $this->assertStringContainsString('Delivery',$html);
        $response = $controller->show(Request::create('/','GET',['pdf'=>1]),1,new VendorEvaluationReport());
        $this->assertSame('application/pdf',$response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF',$response->getContent());
    }

    public function test_external_pic_only_receives_own_review(): void
    {
        DB::table('users')->insert(['id'=>2,'name'=>'Other reviewer']);
        DB::table('vendor_evaluation_reviews')->insert(['form_id'=>1,'user_id'=>2,'stage'=>'step_1','answers'=>'[2]','decision'=>'approved']);
        $user = \Mockery::mock(\App\Models\User::class)->makePartial();
        $user->forceFill(['id'=>1]);
        $user->shouldReceive('can')->with('vendor-evaluation.view')->andReturn(false);
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);
        $view = (new \App\Http\Controllers\Admin\VendorEvaluationController())->show($request,1);
        $this->assertSame([1],$view->getData()['reviews']->pluck('user_id')->all());
        $user->id = 99;
        try {
            (new \App\Http\Controllers\Admin\VendorEvaluationController())->show($request,1);
            $this->fail('An unassigned non-Purchasing user must not see the form.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403,$exception->getStatusCode());
        }
    }

    public function test_approval_inbox_only_lists_assigned_vendor_tasks(): void
    {
        $user = \Mockery::mock(\App\Models\User::class)->makePartial();
        $user->forceFill(['id'=>2]);
        $user->shouldReceive('hasAnyRole')->andReturn(true);
        \Illuminate\Support\Facades\Auth::setUser($user);
        DB::table('vendor_evaluation_reviews')->insert(['form_id'=>2,'user_id'=>2,'stage'=>'step_2','answers'=>'[]','decision'=>'approved']);
        $service = \Mockery::mock(\App\Services\ApprovalService::class);
        $service->shouldReceive('getPendingApprovalsForUser')->with(2)->andReturn(collect());
        $data = (new \App\Http\Controllers\Admin\ApprovalProcessController($service))->myApprovals()->getData();
        $this->assertSame([2],$data['evaluationTasks']->pluck('form_id')->all());
    }
}
