<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class VendorEvaluationDashboard
{
    public function summary(): array
    {
        $forms = DB::table('vendor_evaluation_forms as f')->join('vendor_rubrics as t','t.id','=','f.rubric_id')
            ->join('company_informations as v','v.id','=','f.vendor_id')->where('f.stage','approved')->where('f.is_simulation',false)
            ->orderByDesc('f.period_end')->orderByDesc('f.id')->get(['f.*','t.name as template_name','t.version','t.criteria','t.scoring_policy','v.name as vendor_name']);
        $reviews = DB::table('vendor_evaluation_reviews')->whereIn('form_id',$forms->pluck('id'))->get()->groupBy('form_id');
        $calculator = new VendorEvaluationReport();
        $forms = $forms->unique(fn ($f) => "$f->vendor_id:$f->rubric_id:$f->period_start:$f->period_end");
        foreach ($forms as $form) $form->result = $calculator->build(json_decode($form->criteria,true),$reviews[$form->id] ?? [],json_decode($form->scoring_policy ?? 'null',true),$form->stage);
        $scored = $forms->filter(fn ($f) => $f->result['rankable']);
        return [
            'count'=>$forms->unique('vendor_id')->count(),
            'distribution'=>$scored->countBy(fn ($f) => $f->result['category']),
            'groups'=>$scored->groupBy(fn ($f) => "$f->rubric_id:$f->period_start:$f->period_end")->take(3)->map(fn ($group) => [
                'sample'=>$group->first(),
                'best'=>$group->sortByDesc(fn ($f) => $f->result['score'])->take(5),
                'attention'=>$group->sortBy(fn ($f) => $f->result['score'])->take(5),
            ]),
        ];
    }
}
