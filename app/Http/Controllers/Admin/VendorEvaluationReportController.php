<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\VendorRubric;
use App\Services\VendorEvaluationReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VendorEvaluationReportController extends Controller
{
    public function index(Request $request, VendorEvaluationReport $calculator)
    {
        $filters = $request->validate([
            'simulation' => 'nullable|in:0,1',
            'rubric_id' => 'nullable|integer|exists:vendor_rubrics,id',
            'period_start' => 'nullable|date', 'period_end' => 'nullable|date|after_or_equal:period_start',
            'office_id' => 'nullable|integer|exists:master_offices,id', 'department_id'=>'nullable|integer|exists:master_departments,id', 'kind' => 'nullable|in:goods,services',
            'category' => 'nullable|in:excellent,good,fair,improve', 'vendor_id' => 'nullable|integer',
            'tab' => 'nullable|in:results,analysis',
        ]);
        $query = DB::table('vendor_evaluation_forms as f')->join('company_informations as v', 'v.id', '=', 'f.vendor_id')
            ->join('vendor_rubrics as t', 't.id', '=', 'f.rubric_id')->where('f.stage', 'approved')->where('f.is_simulation', (bool)($filters['simulation'] ?? false));
        foreach (['rubric_id'=>'f.rubric_id','office_id'=>'t.office_id','department_id'=>'t.department_id','kind'=>'t.kind'] as $key=>$column) {
            if (!empty($filters[$key])) $query->where($column, $filters[$key]);
        }
        if (!empty($filters['period_start'])) $query->whereDate('f.period_start', '>=', $filters['period_start']);
        if (!empty($filters['period_end'])) $query->whereDate('f.period_end', '<=', $filters['period_end']);
        $forms = $query->orderByDesc('f.period_end')->orderByDesc('f.id')->get(['f.*','v.name as vendor_name','t.name as template_name','t.version','t.criteria','t.scoring_policy']);
        $reviews = DB::table('vendor_evaluation_reviews')->whereIn('form_id', $forms->pluck('id'))->get()->groupBy('form_id');
        $results = $forms->map(function ($form) use ($reviews, $calculator) {
            $form->result = $calculator->build(json_decode($form->criteria, true), $reviews[$form->id] ?? [], json_decode($form->scoring_policy ?? 'null', true), $form->stage);
            return $form;
        });
        $results = $results->unique(fn ($f) => "$f->vendor_id:$f->rubric_id:$f->period_start:$f->period_end");
        foreach ($results as $form) {
            $prior = $results->first(fn ($p) => $p->vendor_id === $form->vendor_id && $p->rubric_id === $form->rubric_id && $p->period_end < $form->period_start && $p->result['rankable']);
            $form->delta = $prior && $form->result['rankable'] ? round($form->result['score'] - $prior->result['score'], 2) : null;
            $form->comparison_period = $prior ? $prior->period_start.' – '.$prior->period_end : null;
        }
        // One final evaluation per vendor within each exact template version and period.
        $ranked = $results->unique(fn ($f) => "$f->vendor_id:$f->rubric_id:$f->period_start:$f->period_end")
            ->filter(fn ($f) => $f->result['rankable'])->groupBy(fn ($f) => "$f->rubric_id:$f->period_start:$f->period_end")
            ->map(fn ($group) => $group->sortByDesc(fn ($f) => $f->result['score'])->values());
        foreach ($ranked as $group) {
            $previous = null; $rank = 0;
            foreach ($group as $i=>$form) {
                if ($previous !== $form->result['score']) $rank = $i + 1;
                $form->rank = $rank; $previous = $form->result['score'];
            }
        }
        if (!empty($filters['vendor_id'])) $results = $results->where('vendor_id', $filters['vendor_id']);
        if (!empty($filters['category'])) $results = $results->filter(fn ($f) => $f->result['category'] === $filters['category']);
        $distribution = $results->filter(fn ($f) => $f->result['rankable'])->countBy(fn ($f) => $f->result['category']);
        $weaknesses = collect();
        foreach ($results as $form) {
            if (!$form->result['rankable']) continue;
            foreach ($form->result['parameters'] as $index=>$parameter) {
                if ($parameter['score'] === null) continue;
                $key = $form->rubric_id.':'.$index;
                $item = $weaknesses->get($key, ['title'=>$parameter['criterion']['title'],'template'=>$form->template_name.' · v'.$form->version,'scores'=>[]]);
                $item['scores'][] = $parameter['score']; $weaknesses->put($key, $item);
            }
        }
        $weaknesses = $weaknesses->map(fn ($item) => $item + ['average'=>round(array_sum($item['scores']) / count($item['scores']),2)])->sortBy('average');
        $results = $results->sortBy([['rubric_id','asc'],['period_end','desc'],['period_start','desc'],['rank','asc']]);
        return view('admin.rubrics.reports', compact('results','filters','distribution','weaknesses') + [
            'templates'=>VendorRubric::orderBy('name')->get(),
            'offices'=>\App\Models\MasterOffice::orderBy('name')->get(['id','name']),
            'departments'=>\App\Models\MasterDepartment::orderBy('name')->get(['id','name']),
            'vendors'=>DB::table('company_informations')->where('type','vendor')->orderBy('name')->pluck('name','id'),
        ]);
    }

    public function show(Request $request, int $id, VendorEvaluationReport $calculator)
    {
        $form = DB::table('vendor_evaluation_forms')->find($id);
        abort_unless($form, 404);
        $template = VendorRubric::findOrFail($form->rubric_id);
        $vendor = DB::table('company_informations')->find($form->vendor_id);
        $reviews = DB::table('vendor_evaluation_reviews as r')->leftJoin('users as u','u.id','=','r.user_id')
            ->leftJoin('master_departments as d','d.id','=','u.department_id')->leftJoin('master_divisions as v','v.id','=','u.division_id')
            ->where('r.form_id',$id)->orderBy('r.id')->get(['r.*','u.name','d.name as department_name','v.name as division_name']);
        $result = $calculator->build($template->criteria, $reviews, $template->scoring_policy, $form->stage);
        $html = view('admin.rubrics.report', compact('form','template','vendor','reviews','result'));
        if ($request->boolean('pdf')) {
            \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/cache/mpdf'));
            $pdf = new \Mpdf\Mpdf(['tempDir'=>storage_path('framework/cache/mpdf')]);
            $pdf->WriteHTML($html->render());
            return response($pdf->Output('', 'S'), 200, ['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="vendor-evaluation-'.$id.'.pdf"']);
        }
        return $html;
    }
}
