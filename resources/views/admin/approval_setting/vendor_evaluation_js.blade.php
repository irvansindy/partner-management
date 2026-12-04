<script>
$(function () {
    const modal = $('#vendorEvaluationFlowModal');
    const form = $('#vendorEvaluationFlowForm');
    const message = $('#evaluationFlowMessage');
    const flows = @json($evaluationFlows);
    const users = @json($evaluationUsers);
    const groups = @json(collect(['unit', 'manager', 'director'])->mapWithKeys(fn ($stage) => [$stage => __('rubric.'.$stage)]));
    const list = $('#evaluationStages');
    $('#evaluation_flow_table').DataTable({
        pageLength: 10, autoWidth: false,
        columnDefs: [{ targets: -1, orderable: false, searchable: false }],
        language: $('#approval_table').DataTable().settings()[0].oLanguage
    });
    function renumber() {
        list.children().each(function (i) {
            $(this).find('.approver-step-card__number').text(i + 1);
            $(this).find('.evaluation-users').attr('name', 'stages[' + i + '][users][]').attr('aria-label', @json(__('approval.stage_pic')).replace(':number', i + 1));
            $(this).find('.evaluation-group').attr('name', 'stages[' + i + '][criteria_stage]');
            $(this).find('.evaluation-remove').prop('disabled', list.children().length === 1);
        });
        $('#evaluationAddStage').prop('disabled', list.children().length >= 30);
    }
    function addStage(stage) {
        const row = $('<div class="approver-step-card"><span class="approver-step-card__number"></span><div class="form-group mb-0"></div><button type="button" class="btn btn-outline-danger approver-step-card__remove evaluation-remove"><i class="fas fa-trash-alt" aria-hidden="true"></i></button></div>');
        row.find('button').attr('aria-label', @json(__('approval.Remove approval step')));
        const fields = row.find('.form-group');
        $('<label class="evaluation-field-label">').text(@json(__('rubric.criteria_group'))).appendTo(fields);
        const group = $('<select class="form-control evaluation-group" required>').appendTo(fields);
        Object.entries(groups).forEach(([id, name]) => group.append(new Option(name, id, false, stage.criteria_stage === id)));
        $('<label class="evaluation-field-label mt-3">').text(@json(__('approval.PIC tahap'))).appendTo(fields);
        const select = $('<select class="form-control evaluation-users" multiple required>').appendTo(fields);
        users.forEach(user => {
            const organization = @json(__('rubric.pic_division')) + ': ' + user.division + ' · ' + @json(__('rubric.pic_department')) + ': ' + user.department;
            const option = new Option(user.name + ' — ' + organization, user.id, false, (stage.users || []).map(String).includes(String(user.id)));
            $(option).data('pic-name', user.name).data('organization', organization);
            select.append(option);
        });
        list.append(row);
        group.select2({ width: '100%', dropdownParent: modal, dropdownCssClass: 'approval-select2-dropdown' });
        select.select2({ width: '100%', dropdownParent: modal, dropdownCssClass: 'approval-select2-dropdown', placeholder: @json(__('approval.Pilih PIC')),
            templateResult: function (item) {
                if (!item.id) return item.text;
                const option = $(item.element);
                return $('<div>').append($('<strong>').text(option.data('pic-name')))
                    .append($('<small class="d-block evaluation-pic-organization">').text(option.data('organization')));
            }
        });
        renumber();
    }
    function prepare(flow) {
        form[0].reset();
        list.find('select').each(function () { if ($(this).hasClass('select2-hidden-accessible')) $(this).select2('destroy'); });
        list.empty();
        message.addClass('d-none');
        const editing = !!flow;
        modal.find('.evaluation-create-fields').toggleClass('d-none', editing);
        modal.find('.evaluation-review-fields').toggleClass('d-none', !editing);
        $('#evaluation_name').prop('disabled', editing);
        $('#evaluation_flow_id').prop('disabled', !editing).val(flow ? flow.id : '');
        $('#vendorEvaluationFlowTitle').text(editing ? @json(__('approval.Atur Tahap dan PIC')) : @json(__('rubric.flow_title')));
        $('#evaluationFlowSubtitle').text(editing ? @json(__('approval.Tahap dijalankan berurutan dari atas ke bawah.')) : @json(__('rubric.flow_modal_help')));
        $('#evaluationSaveLabel').text(editing ? @json(__('approval.Simpan urutan')) : @json(__('approval.Create Template')));
        if (flow) {
            $('#evaluationFlowName').text(flow.name);
            const reviewers = typeof flow.reviewers === 'string' ? JSON.parse(flow.reviewers) : flow.reviewers;
            const stages = Array.isArray(reviewers) ? reviewers : Object.entries(reviewers).filter(([, ids]) => ids.length).map(([key, ids]) => ({ criteria_stage: key, users: ids }));
            (stages.length ? stages : [{ criteria_stage: 'unit', users: [] }]).forEach(addStage);
        }
    }
    modal.on('show.bs.modal', function (event) {
        if (event.target !== modal[0]) return;
        const id = $(event.relatedTarget).data('flow-id');
        prepare(flows.find(item => String(item.id) === String(id)));
    });
    $(document).on('click', '.evaluation-edit', function () { modal.modal('show', this); });
    modal.on('click', '[data-dismiss="modal"]', function (event) {
        event.preventDefault();
        event.stopPropagation();
        modal.modal('hide');
    });
    $('#evaluationAddStage').on('click', function () { if (list.children().length < 30) addStage({ criteria_stage: 'unit', users: [] }); });
    list.on('click', '.evaluation-remove', function () {
        if (list.children().length < 2) return;
        const row = $(this).closest('.approver-step-card');
        row.find('select').select2('destroy');
        row.remove();
        renumber();
    });
    form.on('submit', function (event) {
        event.preventDefault();
        const button = form.find('[type="submit"]');
        if (button.prop('disabled')) return;
        button.prop('disabled', true);
        $.ajax({ url: form.attr('action'), method: 'POST', data: form.serialize(), headers: { Accept: 'application/json' } })
            .done(function () { window.location.reload(); })
            .fail(function (xhr) {
                const errors = xhr.responseJSON && xhr.responseJSON.errors;
                message.removeClass('d-none').addClass('alert-danger').text(errors ? Object.values(errors).flat().join(' ') : @json(__('rubric.flow_save_error')));
            })
            .always(function () { button.prop('disabled', false); });
    });
    @if(request()->boolean('evaluation-reviewers'))
        modal.modal('show');
    @endif
});
</script>
