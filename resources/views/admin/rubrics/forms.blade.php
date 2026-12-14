@extends('layouts.main')
@section('content')
@push('styles')
<link rel="stylesheet" href="{{ asset('vendor/datatables/css/dataTables.bootstrap4.min.css') }}">
@include('admin.form_links._alpha_styles')
<style>
#evaluation-detail-content h1 {font-size:24px} #evaluation-detail-content h2 {font-size:18px}
.evaluation-modal label {display:block;position:static!important;transform:none!important;margin-bottom:8px}
.evaluation-modal .form-group {margin-bottom:20px}
.evaluation-modal .form-control {box-sizing:border-box;width:100%;height:48px;padding:10px 14px}
.evaluation-modal .modal-content {border-radius:12px;overflow:hidden}
.evaluation-modal .modal-header,.evaluation-modal .modal-body,.evaluation-modal .modal-footer {padding:24px}
.evaluation-modal .modal-body {max-height:65vh;overflow:auto}
.evaluation-modal .modal-footer {gap:10px}
</style>
@endpush
<div class="container-fluid form-links-page">
<div class="page-heading"><div><h2>{{ __('rubric.forms') }}</h2><p>{{ __('rubric.list_help') }}</p></div>
@can('vendor-evaluation.create')<button type="button" class="btn btn-primary" id="evaluation-create"><i class="fas fa-plus mr-1"></i>{{ __('rubric.submit_form') }}</button>@endcan
</div>
@include('admin.rubrics.report_navigation')
@php
$actualForms=$forms->reject(fn($f) => $f->is_simulation ?? false);
$approved=$actualForms->where('stage','approved')->count(); $rejected=$actualForms->where('stage','rejected')->count();
$summary=[['total',$actualForms->count(),'stat-total'],['in_progress',$actualForms->count()-$approved-$rejected,'stat-progress'],['approved',$approved,'stat-approved'],['rejected',$rejected,'stat-rejected']];
@endphp
<div class="form-link-stats">
@foreach($summary as [$key,$count,$class])<div class="stat-card {{ $class }}"><h3>{{ $count }}</h3><span>{{ __('rubric.'.$key) }}</span></div>@endforeach
</div>
<div class="card"><div class="card-body"><div class="table-responsive">
<table id="evaluation-table" class="table table-bordered table-striped" style="width:100%">
<thead><tr><th>ID</th><th>Vendor</th><th>{{ __('rubric.title') }}</th><th>{{ __('rubric.period_start') }}</th><th>{{ __('rubric.period_end') }}</th><th>{{ __('admin.Status') }}</th><th>{{ __('admin.Actions') }}</th></tr></thead>
<tbody>@foreach($forms as $f)<tr>
<td>{{ $f->id }}</td><td>{{ $f->vendor_name }}</td><td>{{ $f->template_name }}</td><td>{{ $f->period_start }}</td><td>{{ $f->period_end }}</td>
<td>{{ str_starts_with($f->stage,'step_') ? __('rubric.stage_number',['number'=>substr($f->stage,5)]) : __('rubric.'.$f->stage) }}</td>
<td class="text-nowrap"><button type="button" class="btn btn-primary btn-sm evaluation-detail" data-url="{{ route('evaluations.show',$f->id) }}">{{ __('rubric.view_evaluation') }}</button>
<button type="button" class="btn btn-outline-primary btn-sm" data-report-url="{{ route('evaluations.report',$f->id) }}">{{ __('evaluation.report') }}</button>
@can('vendor-evaluation.create')
@if($f->editable)<button class="btn btn-outline-primary btn-sm evaluation-edit" type="button" data-id="{{ $f->id }}">{{ __('rubric.edit_evaluation') }}</button>@endif
@endcan
</td></tr>@endforeach</tbody></table>
</div></div></div>
</div>
@can('vendor-evaluation.create')
<div class="modal fade evaluation-modal" id="evaluation-modal" tabindex="-1" role="dialog" aria-labelledby="evaluation-modal-title" aria-hidden="true">
<div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
<div class="modal-header"><h5 class="modal-title" id="evaluation-modal-title"></h5><button type="button" class="close" data-close-evaluation aria-label="{{ __('admin.Cancel') }}">&times;</button></div>
<form id="evaluation-form" action="{{ route('evaluations.store') }}" method="post">@csrf
<div class="modal-body">
<div id="evaluation-errors" class="alert alert-danger" role="alert" hidden></div>
<p class="text-muted">{{ __('rubric.edit_help') }}</p>
@if(count($vendors) === 0)<p>{{ __('rubric.no_eligible_vendors') }}</p>@endif
@if($templates->isEmpty())<p>{{ __('rubric.no_published_templates') }}</p>@endif
<div class="form-group"><label for="evaluation-vendor">Vendor</label><select id="evaluation-vendor" name="vendor_id" class="form-control" required><option value="">{{ __('rubric.choose_vendor') }}</option>
@foreach($vendors as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></div>
<div class="form-group"><label for="evaluation-template">{{ __('rubric.title') }}</label><select id="evaluation-template" name="rubric_id" class="form-control" required><option value="">{{ __('rubric.choose_template') }}</option>
@foreach($templates as $t)<option value="{{ $t->id }}">{{ $t->name }} · v{{ $t->version }} · {{ $t->area }}@if($t->department_name) · {{ $t->department_name }}@endif · {{ __('rubric.'.$t->kind) }}</option>@endforeach</select></div>
<div class="row">@foreach(['period_start','period_end'] as $key)<div class="col-md-6 form-group"><label for="evaluation-{{ $key }}">{{ __('rubric.'.$key) }}</label><input id="evaluation-{{ $key }}" type="date" required class="form-control" name="{{ $key }}"></div>@endforeach</div>
</div><div class="modal-footer"><button type="button" class="btn btn-light" data-close-evaluation>{{ __('admin.Cancel') }}</button><button class="btn btn-primary" type="submit">{{ __('rubric.save_evaluation') }}</button></div>
</form></div></div></div>
@endcan
<div class="modal fade evaluation-modal" id="evaluation-detail-modal" tabindex="-1" role="dialog" aria-labelledby="evaluation-detail-title" aria-hidden="true">
<div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
<div class="modal-header"><h5 id="evaluation-detail-title" class="modal-title">{{ __('rubric.view_evaluation') }}</h5><button type="button" class="close" data-close-detail aria-label="{{ __('rubric.close') }}">&times;</button></div>
<div class="modal-body" id="evaluation-detail-content" aria-live="polite"></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-close-detail>{{ __('rubric.close') }}</button></div>
</div></div></div>
@include('admin.rubrics.report_modal')
@endsection
@push('scripts')
<script src="{{ asset('vendor/datatables/js/jquery.dataTables.min.js') }}"></script>
<script src="{{ asset('vendor/datatables/js/dataTables.bootstrap4.min.js') }}"></script>
<script>
$(function(){
 $('#evaluation-table').DataTable({order:[[0,'desc']],autoWidth:false,columnDefs:[{targets:-1,orderable:false,searchable:false}],language:{search:@json(__('form_links.search')),lengthMenu:@json(__('form_links.length')),info:@json(__('form_links.info')),infoEmpty:@json(__('form_links.info_empty')),infoFiltered:@json(__('form_links.filtered')),emptyTable:@json(__('rubric.no_forms')),zeroRecords:@json(__('form_links.No matching form links found')),paginate:{previous:@json(__('form_links.previous')),next:@json(__('form_links.next'))}}});
 const detailModal=$('#evaluation-detail-modal'); const detailContent=$('#evaluation-detail-content'); let detailRequest=null;
 $(document).on('click','.evaluation-detail',function(){
  if(detailRequest) detailRequest.abort();
  detailContent.text(@json(__('rubric.loading_detail'))); detailModal.modal('show');
  detailRequest=$.ajax({url:$(this).data('url'),dataType:'html'})
   .done(html=>detailContent.html(html))
   .fail((xhr,status)=>{if(status!=='abort')detailContent.text(@json(__('rubric.detail_failed')));});
 });
 detailModal.on('click','[data-close-detail]',()=>detailModal.modal('hide'));
 detailModal.on('hidden.bs.modal',function(){if(detailRequest)detailRequest.abort();detailContent.empty();});
 detailContent.on('submit','form',function(event){
  event.preventDefault(); const assessment=$(this); const buttons=assessment.find('[type="submit"],button[name="decision"]');
  const submitter=event.originalEvent && event.originalEvent.submitter;
  if(!submitter || buttons.prop('disabled'))return;
  const data=assessment.serialize()+'&decision='+encodeURIComponent(submitter.value);
  buttons.prop('disabled',true); assessment.find('[data-submit-error]').remove();
  $.ajax({url:assessment.attr('action'),method:'POST',data:data,headers:{Accept:'application/json'}})
   .done(()=>window.location.reload())
   .fail(xhr=>{const errors=xhr.responseJSON && xhr.responseJSON.errors;$('<p class="alert alert-danger" role="alert" data-submit-error>').text(errors?Object.values(errors).flat().join(' '):@json(__('rubric.evaluation_save_error'))).prependTo(assessment);})
   .always(()=>buttons.prop('disabled',false));
 });
 const records=@json($forms->keyBy('id')); const modal=$('#evaluation-modal'); const form=$('#evaluation-form'); let editing=null;
 function open(record){
  editing=record || null; form[0].reset(); $('#evaluation-errors').prop('hidden',true).empty();
  $('#evaluation-modal-title').text(record ? @json(__('rubric.edit_evaluation')) : @json(__('rubric.submit_form')));
  if(record) ['vendor_id','rubric_id','period_start','period_end'].forEach(key=>form.find('[name="'+key+'"]').val(record[key]));
  modal.modal('show');
 }
 $('#evaluation-create').on('click',()=>open(null));
 $(document).on('click','.evaluation-edit',function(){open(records[$(this).data('id')]);});
 modal.on('click','[data-close-evaluation]',function(event){event.preventDefault();modal.modal('hide');});
 form.on('submit',function(event){
  event.preventDefault(); const button=form.find('[type="submit"]'); if(button.prop('disabled'))return;
  button.prop('disabled',true);
  $.ajax({url:editing ? @json(url('admin/vendor-evaluations'))+'/'+editing.id : form.attr('action'),method:'POST',data:form.serialize()+(editing?'&_method=PUT':''),headers:{Accept:'application/json'}})
   .done(()=>window.location.reload())
   .fail(xhr=>{const errors=xhr.responseJSON && xhr.responseJSON.errors;$('#evaluation-errors').prop('hidden',false).text(errors?Object.values(errors).flat().join(' '):@json(__('rubric.evaluation_save_error')));})
   .always(()=>button.prop('disabled',false));
 });
});
</script>
@endpush
