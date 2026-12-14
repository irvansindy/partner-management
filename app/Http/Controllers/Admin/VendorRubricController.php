<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\VendorRubric;
use App\Models\MasterOffice;
use App\Models\MasterDepartment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VendorRubricController extends Controller
{
    const STAGES = ['unit', 'manager', 'director'];
    const TYPES = ['ratio', 'target', 'checklist', 'frequency', 'narrative', 'rating'];

    private function approvalFlows()
    {
        return DB::table('vendor_evaluation_flows')->orderBy('name')->get(['id', 'name', 'reviewers'])->map(function ($flow) {
                $raw = json_decode($flow->reviewers, true);
                $flow->stages = array_is_list($raw) ? $raw : collect($raw)->map(fn ($users, $key) => ['criteria_stage' => $key, 'users' => $users])->values()->all();
                return $flow;
            });
    }

    public function index()
    {
        return view('admin.rubrics.index', ['templates' => VendorRubric::latest('id')->get(), 'approvalFlows' => $this->approvalFlows()] + $this->masterOptions());
    }

    private function masterOptions(): array
    {
        return ['offices'=>MasterOffice::orderBy('name')->get(['id','name']), 'departments'=>MasterDepartment::orderBy('name')->get(['id','name'])];
    }

    private function organizationNames(array $data): array
    {
        $data['area'] = MasterOffice::findOrFail($data['office_id'])->name;
        $data['department_name'] = MasterDepartment::findOrFail($data['department_id'])->name;
        return $data;
    }

    public function create(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'office_id'=>'required|integer|exists:master_offices,id', 'department_id'=>'required|integer|exists:master_departments,id', 'kind' => 'required|in:goods,services', 'approval_flow_id' => 'required|integer|exists:vendor_evaluation_flows,id']);
        $data = $this->organizationNames($data);
        $rubric = VendorRubric::create($data + ['family' => Str::uuid()->toString(), 'version' => 1, 'criteria' => []]);
        return redirect()->route('rubrics.edit', $rubric);
    }

    public function edit(VendorRubric $rubric)
    {
        return view('admin.rubrics.edit', ['rubric' => $rubric, 'types' => self::TYPES, 'stages' => self::STAGES, 'approvalFlows' => $this->approvalFlows(), 'reviewerNames' => \App\Models\User::pluck('name', 'id')] + $this->masterOptions());
    }

    public function preview(Request $request, VendorRubric $rubric)
    {
        $data = $request->validate([
            'index' => 'required|integer|min:0',
            'actual' => 'required|numeric|min:0',
            'base' => 'nullable|numeric|gt:0',
        ]);
        $criterion = $rubric->criteria[$data['index']] ?? null;
        abort_unless($criterion && in_array($criterion['type'], ['ratio', 'target', 'checklist', 'frequency'], true), 422);
        if (isset($criterion['score_target'], $criterion['direction'])) {
            $score = app(\App\Services\VendorEvaluationReport::class)->score($criterion, $data['actual']);
            return back()->with('rubric_preview', $criterion['title'].' · '.__('evaluation.score').': '.$score);
        }
        $base = $criterion['type'] === 'target' ? $criterion['target'] : ($data['base'] ?? null);
        if ($base <= 0 || ($criterion['type'] === 'checklist' && $data['actual'] > $base)) {
            throw ValidationException::withMessages(['base' => __('rubric.invalid_base')]);
        }
        $value = $data['actual'] / $base;
        $result = $criterion['type'] === 'frequency' ? round($value, 4) : round($value * 100, 2).' %';
        return back()->with('rubric_preview', $criterion['title'].' · '.$result);
    }

    public function change(Request $request, VendorRubric $rubric)
    {
        $action = $request->validate(['action' => 'required|in:save,publish,clone,archive'])['action'];
        $result = DB::transaction(function () use ($rubric, $action, $request) {
            $versions = VendorRubric::where('family', $rubric->family)->orderBy('version')->lockForUpdate()->get();
            $current = $versions->find($rubric->id);
            if ($action === 'clone') {
                $copy = $current->replicate();
                $copy->version = $versions->max('version') + 1;
                $copy->status = 'draft';
                $copy->save();
                return $copy;
            }
            if ($action === 'archive') {
                $current->update(['status' => 'archived']);
                return $current;
            }
            abort_unless($current->status === 'draft', 409);
            $request->validate(['approval_flow_id' => 'required|integer|exists:vendor_evaluation_flows,id']);
            $flow = $this->approvalFlows()->firstWhere('id', (int)$request->approval_flow_id);
            $stageKeys = array_map(fn ($i) => 'step_'.($i + 1), array_keys($flow->stages));
            $data = $request->validate([
                'name' => 'required|string|max:255', 'office_id'=>'required|integer|exists:master_offices,id', 'department_id'=>'required|integer|exists:master_departments,id', 'kind' => 'required|in:goods,services', 'approval_flow_id' => 'required|integer|exists:vendor_evaluation_flows,id',
                'scoring_policy' => 'required|array:excellent,good,fair',
                'scoring_policy.excellent' => 'required|numeric|gt:scoring_policy.good|max:100',
                'scoring_policy.good' => 'required|numeric|gt:scoring_policy.fair|max:100',
                'scoring_policy.fair' => 'required|numeric|min:0|max:100',
                'criteria' => 'sometimes|array', 'criteria.*' => 'array:title,stage,type,details,unit,target,weight,direction,score_target',
                'criteria.*.weight' => 'nullable|numeric|gt:0|max:1000',
                'criteria.*.direction' => 'nullable|in:higher,lower',
                'criteria.*.score_target' => 'nullable|numeric|gt:0',
                'criteria.*.title' => 'required|string|max:255', 'criteria.*.stage' => ['required', Rule::in($stageKeys)],
                'criteria.*.type' => ['required', Rule::in(self::TYPES)], 'criteria.*.details' => 'required|string|max:4000',
                'criteria.*.unit' => 'nullable|string|max:60', 'criteria.*.target' => 'nullable|numeric',
            ]);
            $data = $this->organizationNames($data);
            $rows = collect($data['criteria'] ?? [])->values()->map(function ($row) {
                if ($row['type'] === 'ratio') $row['unit'] = '%';
                return $row;
            });
           foreach ($rows as $i => $row) {
                if ($row['type'] === 'rating' && count(array_filter(array_map('trim', preg_split('/\R/u', $row['details'])), fn ($line) => $line !== '')) !== 5) {
                    throw ValidationException::withMessages(["criteria.$i.details" => __('rubric.rating_invalid', ['parameter' => $row['title'], 'stage' => substr($row['stage'], 5)])]);
                }
                if ($row['type'] === 'target' && !isset($row['target'])) {
                    throw ValidationException::withMessages(["criteria.$i.target" => __('rubric.target_required')]);
                }
            }
            if ($action === 'publish') {
                foreach ($rows as $i => $row) {
                    if ($row['type'] !== 'narrative' && empty($row['weight'])) {
                        throw ValidationException::withMessages(["criteria.$i.weight" => __('evaluation.weight_required')]);
                    }
                    if (!in_array($row['type'], ['narrative', 'rating']) && (empty($row['score_target']) || empty($row['direction']))) {
                        throw ValidationException::withMessages(["criteria.$i.score_target" => __('evaluation.scoring_required')]);
                    }
                }
                if (!$stageKeys || collect($flow->stages)->contains(fn ($stage) => empty($stage['users']))) {
                    throw ValidationException::withMessages(['approval_flow_id' => __('rubric.no_flow')]);
                }
                $missing = [];
                foreach ($stageKeys as $stage) {
                    $types = $rows->where('stage', $stage)->pluck('type')->all();
                    $label = __('rubric.stage_number', ['number' => substr($stage, 5)]);
                    if (!array_intersect($types, ['ratio', 'target', 'checklist', 'frequency'])) {
                        $missing[] = __('rubric.missing_measure', ['stage' => $label]);
                    }
                    if (!in_array('narrative', $types, true)) {
                        $missing[] = __('rubric.missing_narrative', ['stage' => $label]);
                    }
                }
                if ($missing) {
                    throw ValidationException::withMessages(['criteria' => $missing]);
                }
                $current->status = 'published';
            }
            $data['criteria'] = $rows->all();
            $data['approval_stages'] = $flow->stages;
            $current->fill($data)->save();
            return $current;
        }, 3);
        return redirect()->route('rubrics.edit', $result);
    }
}
