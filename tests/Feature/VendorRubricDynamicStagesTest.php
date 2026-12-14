<?php
namespace Tests\Feature;
use App\Http\Controllers\Admin\VendorRubricController;
use App\Models\VendorRubric;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;
class VendorRubricDynamicStagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']); DB::purge('sqlite');
        foreach (['master_offices', 'master_departments'] as $table) {
            Schema::create($table, function (Blueprint $t) { $t->id(); $t->string('name'); });
            DB::table($table)->insert(['id'=>1, 'name'=>$table === 'master_offices' ? 'Cimanggis' : 'Purchasing']);
        }
        Schema::create('vendor_evaluation_flows', function (Blueprint $t) { $t->id(); $t->string('name'); $t->text('reviewers'); });
        Schema::create('vendor_rubrics', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('family'); $t->integer('version'); $t->string('status')->default('draft'); $t->integer('office_id')->nullable(); $t->integer('department_id')->nullable(); $t->string('department_name')->nullable();
            $t->string('area'); $t->string('kind'); $t->integer('approval_flow_id'); $t->text('criteria'); $t->text('approval_stages')->nullable(); $t->text('scoring_policy')->nullable(); $t->timestamps();
        });
        DB::table('vendor_evaluation_flows')->insert(['id'=>1,'name'=>'Four stages','reviewers'=>json_encode(array_fill(0,4,['criteria_stage'=>'unit','users'=>[1]]))]);
    }
    private function submit(array $rows): VendorRubric
    {
        $rubric = VendorRubric::create(['name'=>'Test','family'=>'test','version'=>1,'status'=>'draft','area'=>'ICT','kind'=>'goods','approval_flow_id'=>1,'criteria'=>[]]);
        $rows = array_map(fn ($row) => $row + ['weight'=>1,'score_target'=>100,'direction'=>'higher'], $rows);
        $request = Request::create('/', 'POST', ['action'=>'publish','name'=>'Test','office_id'=>1,'department_id'=>1,'kind'=>'goods','approval_flow_id'=>1,'criteria'=>$rows,'scoring_policy'=>['excellent'=>90,'good'=>75,'fair'=>60]]);
        (new VendorRubricController())->change($request,$rubric);
        return $rubric->fresh();
    }
    public function test_publishes_separate_parameters_for_four_dynamic_stages(): void
    {
        $rows=[];
        foreach(range(1,4) as $i) foreach(['ratio','narrative'] as $type) $rows[]=['title'=>'Stage '.$i,'stage'=>'step_'.$i,'type'=>$type,'details'=>'Evidence'];
        $rubric=$this->submit($rows);
        $this->assertSame('published',$rubric->status);
        $this->assertCount(4,$rubric->approval_stages);
        $this->assertCount(8,$rubric->criteria);
        $this->assertSame('Cimanggis', $rubric->area);
        $this->assertSame('Purchasing', $rubric->department_name);
    }
    public function test_create_stores_master_ids_and_names(): void
    {
        (new VendorRubricController())->create(Request::create('/', 'POST', [
            'name'=>'Master template', 'office_id'=>1, 'department_id'=>1, 'kind'=>'goods', 'approval_flow_id'=>1,
        ]));
        $rubric = VendorRubric::firstOrFail();
        $this->assertEquals(1, $rubric->office_id);
        $this->assertEquals(1, $rubric->department_id);
        $this->assertSame('Cimanggis', $rubric->area);
        $this->assertSame('Purchasing', $rubric->department_name);
    }
    public function test_create_rejects_unknown_master_ids(): void
    {
        try {
            (new VendorRubricController())->create(Request::create('/', 'POST', [
                'name'=>'Invalid', 'office_id'=>999, 'department_id'=>999, 'kind'=>'goods', 'approval_flow_id'=>1,
            ]));
            $this->fail('Unknown master records must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('office_id', $exception->errors());
            $this->assertArrayHasKey('department_id', $exception->errors());
            $this->assertSame(0, VendorRubric::count());
        }
    }
    public function test_rating_accepts_five_descriptions_including_zero(): void
    {
        $rows = [];
        foreach (range(1,4) as $i) foreach (['ratio','narrative'] as $type) $rows[] = ['title'=>'Stage '.$i,'stage'=>'step_'.$i,'type'=>$type,'details'=>'Evidence'];
        $rows[] = ['title'=>'Rating','stage'=>'step_1','type'=>'rating','details'=>"0\r\nPoor\r\nFair\r\nGood\r\nExcellent"];
        $this->assertSame('published', $this->submit($rows)->status);
    }
    public function test_rating_rejects_four_descriptions_with_parameter_context(): void
    {
        try {
            $this->submit([['title'=>'Quality','stage'=>'step_1','type'=>'rating','details'=>"Poor\nFair\nGood\nExcellent"]]);
            $this->fail('Four descriptions must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertStringContainsString('Quality', $exception->errors()['criteria.0.details'][0]);
        }
    }
    public function test_cannot_publish_when_one_stage_has_no_parameters(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->submit([['title'=>'Only first','stage'=>'step_1','type'=>'narrative','details'=>'Evidence']]);
    }
    public function test_rejects_stage_outside_selected_workflow(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->submit([['title'=>'Invalid','stage'=>'step_5','type'=>'narrative','details'=>'Evidence']]);
    }
}
