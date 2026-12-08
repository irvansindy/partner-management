<div class="card p-3 mb-3">
    <label for="evaluation-internal-link" class="font-weight-bold">{{ __('rubric.internal_link') }}</label>
    <p class="text-muted mb-2">{{ __('rubric.internal_link_help') }}</p>
    <div class="d-flex flex-wrap align-items-center" style="gap:12px">
        <input id="evaluation-internal-link" class="form-control" style="flex:1 1 260px;min-width:0" readonly value="{{ route('evaluations.show', $form->id) }}">
        <button type="button" id="copy-evaluation-link" class="btn btn-outline-primary"><i class="fas fa-copy mr-1" aria-hidden="true"></i>{{ __('rubric.copy_link') }}</button>
    </div>
    <small id="evaluation-copy-status" class="d-block mt-2" role="status"></small>
</div>
<script>
document.getElementById('copy-evaluation-link').addEventListener('click', async function () {
    const input = document.getElementById('evaluation-internal-link');
    const status = document.getElementById('evaluation-copy-status');
    try {
        if (!navigator.clipboard || !window.isSecureContext) throw new Error('clipboard unavailable');
        await navigator.clipboard.writeText(input.value);
        status.textContent = @json(__('rubric.link_copied'));
    } catch (error) {
        input.focus(); input.select();
        status.textContent = @json(__('rubric.copy_link_manual'));
    }
});
</script>
