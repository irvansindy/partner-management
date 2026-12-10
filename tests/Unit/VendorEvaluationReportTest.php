<?php
namespace Tests\Unit;

use App\Services\VendorEvaluationReport;
use PHPUnit\Framework\TestCase;

class VendorEvaluationReportTest extends TestCase
{
    public function test_scores_both_directions_and_caps_at_one_hundred(): void
    {
        $service = new VendorEvaluationReport();
        $metric = ['type'=>'target','score_target'=>72,'direction'=>'lower'];
        $this->assertSame(50.0, $service->score($metric, 144));
        $this->assertSame(100.0, $service->score($metric, 0));
        $this->assertSame(100.0, $service->score($metric, 36));
        $metric['direction'] = 'higher';
        $this->assertSame(50.0, $service->score($metric, 36));
        $this->assertSame(100.0, $service->score($metric, 144));
        $this->assertNull($service->score(['type'=>'ratio'], 90));
    }
    public function test_averages_reviewers_before_weighting_and_ignores_narratives(): void
    {
        $criteria = [['stage'=>'step_1','type'=>'rating','weight'=>1],['stage'=>'step_2','type'=>'target','weight'=>3,'direction'=>'higher','score_target'=>100],['stage'=>'step_2','type'=>'narrative']];
        $reviews = [(object)['stage'=>'step_1','answers'=>'[5]','decision'=>'approved'],(object)['stage'=>'step_1','answers'=>'[3]','decision'=>'approved'],(object)['stage'=>'step_2','answers'=>'{"1":60,"2":"Evidence"}','decision'=>'approved']];
        $report = (new VendorEvaluationReport())->build($criteria,$reviews,['excellent'=>90,'good'=>75,'fair'=>60],'approved');
        $this->assertSame(65.0,$report['score']);
        $this->assertSame('fair',$report['category']);
        $this->assertTrue($report['rankable']);
    }
    public function test_missing_answers_and_legacy_settings_never_get_a_final_rank(): void
    {
        $service = new VendorEvaluationReport();
        $criteria = [['stage'=>'step_1','type'=>'rating','weight'=>1]];
        $reviews = [(object)['stage'=>'step_1','answers'=>null,'decision'=>null]];
        $policy = ['excellent'=>90,'good'=>75,'fair'=>60];
        $this->assertNull($service->build($criteria,$reviews,$policy,'approved')['score']);
        $reviews[0]->answers = '[5]';
        $this->assertFalse($service->build($criteria,$reviews,null,'approved')['rankable']);
        $this->assertFalse($service->build($criteria,$reviews,$policy,'rejected')['rankable']);
    }
}
