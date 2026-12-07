<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{CompanyInformation, MasterDepartment, MasterOffice, User, VendorRubric};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VendorEvaluationController extends Controller
{
    private function reviewers()
    {
        return User::role(['admin','super-user'])->orderBy('name');
    }

    public function settings()
    {
        return redirect()->route('approval-setting', ['evaluation-reviewers' => 1]);
    }

    public function configure(Request $request)
    {
        if (!$request->filled('flow_id')) {
            $data = $request->validate(['name' => 'required|string|max:255|unique:vendor_evaluation_flows,name']);
            $id = DB::table('vendor_evaluation_flows')->insertGetId([
                'name' => $data['name'], 'reviewers' => json_encode(['unit' => [], 'manager' => [], 'director' => []]),
            ]);
            return response()->json(['message' => __('rubric.saved'), 'id' => $id]);
        }
        $data = $request->validate([
            'flow_id'=>'required|integer|exists:vendor_evaluation_flows,id',
            'stages'=>'required|array|min:1|max:30',
            'stages.*.criteria_stage'=>'required|in:unit,manager,director',
            'stages.*.users'=>'required|array|min:1',
            'stages.*.users.*'=>'required|integer|distinct',
        ]);
        $stages = array_values($data['stages']);
        $ids = array_merge(...array_column($stages, 'users'));
        if ($this->reviewers()->whereIn('id',$ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['unit'=>__('rubric.invalid_pic')]);
        }
        DB::table('vendor_evaluation_flows')->where('id', $data['flow_id'])->update(['reviewers' => json_encode($stages)]);
        if ($request->expectsJson()) {
            return response()->json(['message' => __('rubric.saved'), 'reviewers' => $stages]);
        }
        return redirect()->route('approval-setting', ['evaluation-reviewers' => 1])->with('status', __('rubric.saved'));
    }

    private function vendors($user)
    {
        return CompanyInformation::where('type','vendor')->where('status','approved')
            ->where('location_id',$user->office_id)->where('department_id',$user->department_id);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $reviews = DB::table('vendor_evaluation_reviews')->where('user_id',$user->id);
        $forms = DB::table('vendor_evaluation_forms')->where('created_by',$user->id)
            ->orWhereIn('id',$reviews->select('form_id'))->latest('id')->paginate(25);
        return view('admin.rubrics.forms', [
            'forms'=>$forms,'vendors'=>$user->can('vendor-evaluation.create') ? $this->vendors($user)->orderBy('name')->pluck('name','id') : [],
            'templates'=>VendorRubric::where('status','published')->whereNotNull('approval_flow_id')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['vendor_id'=>'required|integer','rubric_id'=>'required|integer','period_start'=>'required|date','period_end'=>'required|date|after_or_equal:period_start']);
        $user = $request->user();
        $id = DB::transaction(function () use ($data,$user) {
            $this->vendors($user)->findOrFail($data['vendor_id']);
            $rubric = VendorRubric::where('status','published')->lockForUpdate()->findOrFail($data['rubric_id']);
            $flow = DB::table('vendor_evaluation_flows')->where('id',$rubric->approval_flow_id)->lockForUpdate()->first();
            if (!$flow) {
                throw ValidationException::withMessages(['flow'=>__('rubric.no_flow')]);
            }
            $configured = json_decode($flow->reviewers, true);
            $stages = $rubric->approval_stages ?? (array_is_list($configured) ? $configured : collect($configured)->map(fn ($ids, $stage) => ['criteria_stage' => $stage, 'users' => $ids])->values()->all());
            if (!$stages || collect($stages)->contains(fn ($stage) => empty($stage['users']))) {
                throw ValidationException::withMessages(['flow' => __('rubric.no_flow')]);
            }
            $ids = array_merge(...array_column($stages, 'users'));
            if ($this->reviewers()->whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['flow' => __('rubric.invalid_pic')]);
            }
            foreach ($stages as $index => $stage) {
                $criteria = collect($rubric->criteria)->where('stage', $rubric->approval_stages ? 'step_'.($index + 1) : $stage['criteria_stage']);
                if ($criteria->where('type', 'narrative')->isEmpty() || $criteria->whereNotIn('type', ['narrative', 'rating'])->isEmpty()) {
                    throw ValidationException::withMessages(['flow' => __('rubric.no_flow')]);
                }
            }
            $id = DB::table('vendor_evaluation_forms')->insertGetId($data + ['stage'=>'step_1','created_by'=>$user->id,'created_at'=>now(),'updated_at'=>now()]);
            foreach ($stages as $index => $stage) {
                foreach ($stage['users'] as $pic) {
                    DB::table('vendor_evaluation_reviews')->insert(['form_id'=>$id,'stage'=>'step_'.($index + 1),'criteria_stage'=>$rubric->approval_stages ? 'step_'.($index + 1) : $stage['criteria_stage'],'user_id'=>$pic]);
                }
            }
            return $id;
        });
        return redirect()->route('evaluations.show',$id);
    }

    public function show(Request $request, int $id)
    {
        $form = DB::table('vendor_evaluation_forms')->find($id);
        abort_unless($form,404);
        $reviews = DB::table('vendor_evaluation_reviews as r')->leftJoin('users as u','u.id','=','r.user_id')
            ->where('form_id',$id)->orderBy('r.id')->get(['r.*','u.name']);
        abort_unless($form->created_by == $request->user()->id || $reviews->contains('user_id',$request->user()->id),403);
        return view('admin.rubrics.evaluation', ['form'=>$form,'reviews'=>$reviews,'template'=>VendorRubric::findOrFail($form->rubric_id),'vendor'=>CompanyInformation::findOrFail($form->vendor_id)]);
    }

    public function decide(Request $request, int $id)
    {
        DB::transaction(function () use ($request,$id) {
            $form = DB::table('vendor_evaluation_forms')->where('id',$id)->lockForUpdate()->first();
            abort_unless($form,404);
            $review = DB::table('vendor_evaluation_reviews')->where('form_id',$id)->where('user_id',$request->user()->id)->first();
            abort_unless($review,403);
            abort_unless(!$review->decision && $review->stage === $form->stage,409);
            $rules = ['decision'=>'required|in:approved,rejected'];
            $answers = [];
            foreach (VendorRubric::findOrFail($form->rubric_id)->criteria as $i=>$criterion) {
                if ($criterion['stage'] !== ($review->criteria_stage ?? $review->stage)) continue;
                $type = $criterion['type'];
                $rules["answers.$i"] = $type === 'narrative' ? 'required|string|max:4000' : ($type === 'rating' ? 'required|integer|between:1,5' : 'required|numeric|min:0');
                $answers[$i] = $request->input("answers.$i");
            }
            $request->validate($rules);
            DB::table('vendor_evaluation_reviews')->where('id',$review->id)->update(['decision'=>$request->decision,'answers'=>json_encode($answers),'decided_at'=>now()]);
            $pending = DB::table('vendor_evaluation_reviews')->where('form_id',$id)->where('stage',$form->stage);
            $allApproved = !(clone $pending)->where(function ($query) {
                $query->whereNull('decision')->orWhere('decision', '!=', 'approved');
            })->exists();
            if ($request->decision === 'rejected' || $allApproved) {
                $next = DB::table('vendor_evaluation_reviews')->where('form_id', $id)->where('id', '>', $pending->max('id'))->orderBy('id')->value('stage') ?? 'approved';
                DB::table('vendor_evaluation_forms')->where('id',$id)->update(['stage'=>$request->decision === 'rejected' ? 'rejected' : $next,'updated_at'=>now()]);
            }
        });
        return back();
    }
}
