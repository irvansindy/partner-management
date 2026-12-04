<div class="modal fade approval-modal" id="vendorEvaluationFlowModal" tabindex="-1" role="dialog" aria-labelledby="vendorEvaluationFlowTitle" aria-hidden="true" data-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="vendorEvaluationFlowTitle">{{ __('rubric.flow_title') }}</h5>
                    <p id="evaluationFlowSubtitle" class="approval-modal__subtitle">{{ __('rubric.flow_modal_help') }}</p>
                </div>
                <button type="button" class="close" data-dismiss="modal" aria-label="{{ __('admin.Cancel') }}"><span aria-hidden="true">&times;</span></button>
            </div>
            <form id="vendorEvaluationFlowForm" action="{{ route('evaluations.configure') }}" method="post">
                @csrf
                <div class="modal-body">
                    <div class="alert d-none" role="status" id="evaluationFlowMessage"></div>
                    <div class="approval-form-section evaluation-create-fields">
                        <div class="approval-form-section__title"><span class="approval-form-section__number">1</span><div><strong>{{ __('approval.Template identity') }}</strong><small>{{ __('approval.Use a name that clearly identifies the business flow.') }}</small></div></div>
                        <label for="evaluation_name">{{ __('approval.Template name') }} <span class="text-danger">*</span></label>
                        <input class="form-control" id="evaluation_name" name="name" required maxlength="255">
                    </div>
                    <input type="hidden" name="flow_id" id="evaluation_flow_id" disabled>
                    <div class="evaluation-review-fields d-none">
                        <div class="approval-list-header">
                            <div><strong id="evaluationFlowName"></strong><p>{{ __('rubric.all_reviewers_required') }}</p></div>
                            <button type="button" class="btn btn-outline-primary" id="evaluationAddStage"><i class="fas fa-plus mr-1" aria-hidden="true"></i>{{ __('approval.Tambah tahap') }}</button>
                        </div>
                        <div id="evaluationStages" class="approver-list"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-dismiss="modal">{{ __('admin.Cancel') }}</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1" aria-hidden="true"></i><span id="evaluationSaveLabel">{{ __('approval.Create Template') }}</span></button>
                </div>
            </form>
        </div>
    </div>
</div>
