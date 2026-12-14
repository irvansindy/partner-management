@extends('layouts.main')
@push('styles')
<link rel="stylesheet" href="{{ asset('vendor/datatables/css/dataTables.bootstrap4.min.css') }}">
@include('admin.form_links._alpha_styles')
<style>
.rubric-template-list #rubric-template-table th,.rubric-template-list #rubric-template-table td{padding:12px 16px!important;vertical-align:middle;height:auto;line-height:1.5}
.rubric-template-list .dataTables_wrapper label{position:static!important;transform:none!important;display:inline-flex;align-items:center;gap:8px}
.rubric-template-list .dataTables_wrapper input,.rubric-template-list .dataTables_wrapper select{box-sizing:border-box;height:38px!important;min-height:38px;padding:6px 10px!important;margin:0}
.rubric-template-list .dataTables_wrapper select{width:auto;min-width:68px;appearance:auto}
.rubric-template-list .dataTables_wrapper input{width:220px;max-width:100%}
.rubric-template-list .template-status{display:inline-block;padding:4px 9px;border-radius:4px;background:#eef0f5;color:#475569;white-space:nowrap}
.rubric-template-list .template-status--published{background:#e8f5ee;color:#226444}
.rubric-template-list .template-status--draft{background:#fff4df;color:#795610}
</style>
@endpush
@section('content')
<div class="container-fluid py-4">
<h1>{{ __('rubric.title') }}</h1>
<div class="card p-4 mb-3">
@include('admin.rubrics.errors')
<form method="POST" action="{{ route('rubrics.create') }}">@csrf
@include('admin.rubrics.metadata')
<button class="btn btn-primary">{{ __('rubric.create') }}</button>
</form></div>
<section class="card rubric-template-list"><div class="card-header"><h2 class="h5 mb-0">{{ __('rubric.template_list') }}</h2></div><div class="card-body"><div class="table-responsive">
<table id="rubric-template-table" class="table table-striped table-hover" style="width:100%">
<thead><tr><th>ID</th><th>{{ __('rubric.name') }}</th><th>{{ __('rubric.version') }}</th><th>{{ __('rubric.office_area') }}</th><th>{{ __('rubric.department') }}</th><th>{{ __('rubric.kind') }}</th><th>{{ __('admin.Status') }}</th><th>{{ __('admin.Actions') }}</th></tr></thead>
<tbody>
@foreach($templates as $item)
<tr><td>{{ $item->id }}</td><td><a href="{{ route('rubrics.edit',$item) }}">{{ $item->name }}</a></td><td data-order="{{ $item->version }}">v{{ $item->version }}</td><td>{{ $item->area }}</td><td>{{ $item->department_name ?? '—' }}</td><td>{{ __('rubric.'.$item->kind) }}</td><td><span class="template-status template-status--{{ $item->status }}">{{ __('rubric.'.$item->status) }}</span></td><td><a class="btn btn-outline-primary btn-sm text-nowrap" href="{{ route('rubrics.edit',$item) }}">{{ __('rubric.open_template') }}</a></td></tr>
@endforeach
</tbody></table></div></div></section>
</div>
@endsection
@push('scripts')
<script src="{{ asset('vendor/datatables/js/jquery.dataTables.min.js') }}"></script>
<script src="{{ asset('vendor/datatables/js/dataTables.bootstrap4.min.js') }}"></script>
<script>
$(function(){
 $('#rubric-template-table').DataTable({
  autoWidth:false,pageLength:10,order:[[0,'desc']],columnDefs:[{targets:-1,orderable:false,searchable:false}],
  language:{search:@json(__('form_links.search')),lengthMenu:@json(__('form_links.length')),info:@json(__('form_links.info')),infoEmpty:@json(__('form_links.info_empty')),infoFiltered:@json(__('form_links.filtered')),emptyTable:@json(__('rubric.no_templates')),zeroRecords:@json(__('rubric.no_matching_templates')),paginate:{previous:@json(__('form_links.previous')),next:@json(__('form_links.next'))}}
 });
});
</script>
@endpush
