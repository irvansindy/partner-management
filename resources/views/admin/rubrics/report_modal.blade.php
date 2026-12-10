<div class="modal fade" id="report-modal" tabindex="-1" role="dialog" aria-labelledby="report-modal-title" aria-hidden="true"><div class="modal-dialog modal-xl"><div class="modal-content">
<div class="modal-header"><h5 id="report-modal-title">{{ __('evaluation.report') }}</h5><button type="button" class="close" data-dismiss="modal" aria-label="{{ __('rubric.close') }}">&times;</button></div>
<div class="modal-body" style="max-height:65vh;overflow:auto" id="report-frame" aria-live="polite"></div>
<div class="modal-footer"><a id="report-pdf" class="btn btn-primary">{{ __('evaluation.pdf') }}</a><button class="btn btn-light" data-dismiss="modal">{{ __('rubric.close') }}</button></div>
</div></div></div>
@push('scripts')
<script>$(function(){let pending; $(document).on('click','[data-report-url]',function(){const url=$(this).data('report-url');if(pending)pending.abort();$('#report-frame').text(@json(__('rubric.loading_detail')));pending=$.get(url).done(html=>$('#report-frame').html(html)).fail((xhr,status)=>{if(status!=='abort')$('#report-frame').text(@json(__('rubric.detail_failed')));});$('#report-pdf').attr('href',url+'?pdf=1');$('#report-modal').modal('show');});$('#report-modal [data-dismiss]').on('click',()=>$('#report-modal').modal('hide'));$('#report-modal').on('hidden.bs.modal',()=>{if(pending)pending.abort();$('#report-frame').empty();}); });</script>
@endpush
