<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApprovalProcess;
use App\Models\ApprovalProcessStep;
use App\Services\ApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ApprovalProcessController extends Controller
{
    protected $approvalService;

    public function __construct(ApprovalService $approvalService)
    {
        $this->approvalService = $approvalService;
    }

    /**
     * Display list of approval processes
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $this->ensureApprovalRole($user);
        $validated = $request->validate([
            'status' => 'nullable|integer|in:0,1,2,3',
        ], __('approval_validation.messages'), __('approval_validation.attributes'));
        $baseQuery = ApprovalProcess::query();
        $this->scopeAccessibleApprovals($baseQuery, $user);

        $approvalStats = [
            'in_progress' => (clone $baseQuery)->whereIn('status', [ApprovalProcess::STATUS_PENDING, ApprovalProcess::STATUS_IN_PROGRESS])->count(),
            'approved' => (clone $baseQuery)->where('status', ApprovalProcess::STATUS_APPROVED)->count(),
            'rejected' => (clone $baseQuery)->where('status', ApprovalProcess::STATUS_REJECTED)->count(),
            'total' => (clone $baseQuery)->count(),
        ];

        $query = (clone $baseQuery)->with(['company', 'initiator', 'department', 'office', 'steps']);
        if (array_key_exists('status', $validated) && $validated['status'] !== null) {
            $query->where('status', $validated['status']);
        }
        $approvals = $query->latest()->paginate(20);

        return view('admin.approvals.index', compact('approvals', 'approvalStats'));
    }

    /**
     * Display specific approval process detail
     */
    public function show(ApprovalProcess $approval)
    {
        $this->authorizeAccess($approval);

        $approval->load([
            'company.contact',
            'company.formLink',
            'company.address',
            'company.bank',
            'company.liablePeople',
            'company.attachment',
            'steps.approver',
            'initiator',
            'department',
            'office'
        ]);

        $currentStep = $approval->getCurrentStep();
        $progress = $approval->getProgressPercentage();

        return view('admin.approvals.show', compact('approval', 'currentStep', 'progress'));
    }

    /**
     * Display my pending approvals (as approver)
     */
    public function myApprovals()
    {
        $user = Auth::user();
        $this->ensureApprovalRole($user);
        $pendingSteps = $this->approvalService->getPendingApprovalsForUser($user->id);
        $evaluationTasks = \Illuminate\Support\Facades\DB::table('vendor_evaluation_reviews as r')
            ->join('vendor_evaluation_forms as f', 'f.id', '=', 'r.form_id')
            ->join('company_informations as v', 'v.id', '=', 'f.vendor_id')
            ->where('r.user_id', $user->id)->where('f.is_simulation',false)->orderByDesc('f.id')
            ->get(['r.form_id','r.stage','r.decision','f.stage as current_stage','f.period_start','f.period_end','v.name as vendor_name']);

        return view('admin.approvals.my_approvals', compact('pendingSteps', 'evaluationTasks'));
    }

    /**
     * Show approval action form (approve/reject)
     */
    public function showApprovalForm(ApprovalProcessStep $step)
    {
        $step->load('process');
        $this->authorizeAccess($step->process);

        // Check if user is the approver for this step
        if ($step->user_id !== Auth::id()) {
            abort(403, __('approval.Anda bukan approver untuk step ini.'));
        }

        // Check if step is waiting for approval
        if (!$this->canActOnStep($step)) {
            return redirect()->route('admin.approvals.show', $step->approval_id)
                ->with('error', __('approval.This approval step has already been processed.'));
        }

        $step->load(['process.company', 'process.initiator', 'process.steps.approver', 'approver']);
        $user = Auth::user()->loadMissing(['division', 'dept']);
        $requiresFinancialTerms = $step->process->company->type === 'customer'
            && $user->isFatFinanceApprover();

        return view('admin.approvals.action', compact('step', 'requiresFinancialTerms'));
    }

    /**
     * Process approval action (approve/reject)
     */
    public function processAction(Request $request, ApprovalProcessStep $step)
    {
        $step->load('process.company');
        $this->authorizeAccess($step->process);

        // Check if user is the approver
        if ($step->user_id !== Auth::id()) {
            abort(403, __('approval.Anda bukan approver untuk step ini.'));
        }

        abort_unless($this->canActOnStep($step), 409, __('approval.This approval step has already been processed.'));

        $user = Auth::user()->loadMissing(['division', 'dept']);
        $requiresFinancialTerms = $step->process->company->type === 'customer'
            && $user->isFatFinanceApprover();
        $requiresFinancialTermsOnApprove = $requiresFinancialTerms && $request->input('action') === 'approve';

        $validated = $request->validate([
            'action' => 'required|in:approve,reject',
            'notes' => 'nullable|required_if:action,reject|string|max:1000',
            'term_of_payment' => [Rule::requiredIf($requiresFinancialTermsOnApprove), 'nullable', 'string', 'max:255'],
            'credit_limit' => [Rule::requiredIf($requiresFinancialTermsOnApprove), 'nullable', 'integer', 'min:0', 'max:2147483647'],
        ], array_merge(__('approval_validation.messages'), [
            'action.required' => __('approval.Aksi harus dipilih.'),
            'action.in' => __('approval.Aksi tidak valid.'),
            'notes.max' => __('approval.Catatan maksimal 1000 karakter.'),
            'notes.required_if' => __('approval.Alasan penolakan wajib diisi.'),
            'term_of_payment.required' => __('approval.Term of payment wajib diisi oleh PIC FAT–Finance.'),
            'credit_limit.required' => __('approval.Credit limit wajib diisi oleh PIC FAT–Finance.'),
            'credit_limit.integer' => __('approval.Credit limit harus berupa bilangan bulat.'),
            'credit_limit.min' => __('approval.Credit limit tidak boleh kurang dari 0.'),
        ]), __('approval_validation.attributes'));

        try {
            $this->approvalService->processApprovalAction(
                $step,
                $request->action,
                Auth::id(),
                $validated['notes'] ?? null,
                $validated['term_of_payment'] ?? null,
                $validated['credit_limit'] ?? null
            );

            $message = $request->action === 'approve'
                ? __('approval.Data berhasil disetujui!')
                : __('approval.Data berhasil ditolak!');

            return redirect()
                ->route('admin.approvals.show', $step->approval_id)
                ->with('success', $message);

        } catch (\Exception $e) {
            report($e);
            return back()->withInput()->with('error', __('approval.action_failed'));
        }
    }

    /**
     * Authorize user access to approval process
     */
    protected function authorizeAccess(ApprovalProcess $approval): void
    {
        $user = Auth::user();
        $this->ensureApprovalRole($user);
        if ($user->hasRole('super-admin')) {
            return;
        }

        if ($approval->steps()->where('user_id', $user->id)->exists()) {
            return;
        }

        if (!$user->office || !$user->dept ||
            $approval->department_id !== $user->dept->id ||
            $approval->location_id !== $user->office->id) {
            abort(403, __('approval.Anda tidak memiliki akses ke approval ini.'));
        }
    }

    protected function canActOnStep(ApprovalProcessStep $step): bool
    {
        return $step->isWaiting()
            && $step->process->isInProgress()
            && (int) $step->process->step_ordering === (int) $step->step_ordering
            && !in_array($step->process->company->status, ['approved', 'reject', 'rejected'], true);
    }

    protected function ensureApprovalRole($user): void
    {
        if (!$user || !$user->hasAnyRole(['super-admin', 'admin', 'super-user'])) {
            abort(403, __('approval.Anda tidak memiliki izin untuk mengakses approval.'));
        }
    }

    protected function scopeAccessibleApprovals($query, $user): void
    {
        if ($user->hasRole('super-admin')) {
            return;
        }
        if (!$user->office || !$user->dept) {
            abort(403, __('approval.Office dan department pengguna belum dikonfigurasi.'));
        }
        $query->where('location_id', $user->office->id)
            ->where('department_id', $user->dept->id);
    }

    /**
     * Display approval history for a company
     */
    public function companyApprovalHistory($companyId)
    {
        $approval = $this->approvalService->getApprovalProcess($companyId);

        if (!$approval) {
            return back()->with('error', __('approval.Tidak ada riwayat approval untuk data ini.'));
        }

        $this->authorizeAccess($approval);

        return $this->show($approval);
    }
}
