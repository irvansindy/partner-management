@extends('layouts.main')
@section('content')
@push('styles')
<link rel="stylesheet" href="{{ asset('vendor/datatables/css/dataTables.bootstrap4.min.css') }}">
@include('admin.form_links._alpha_styles')
<style>.evaluation-filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:18px}.evaluation-filters label{position:static!important;transform:none!important;display:block}.evaluation-filters .form-control{box-sizing:border-box;height:44px;padding:8px 12px;width:100%}.evaluation-reports table th,.evaluation-reports table td{padding:12px 16px!important;vertical-align:middle}.evaluation-reports .filter-actions{display:flex;gap:12px;justify-content:flex-end;margin-top:20px}</style>
@endpush
<div class="container-fluid form-links-page evaluation-reports">
<div class="page-heading"><h2>{{ __('rubric.forms') }}</h2></div>
@include('admin.rubrics.report_navigation')
<div class="card"><div class="card-body"><form method="get" action="{{ route('evaluations.reports') }}">
<input type="hidden" name="tab" value="{{ request('tab','results') }}"><div class="evaluation-filters">
<label>{{ __('evaluation.data_source') }}<select class="form-control" name="simulation"><option value="0">{{ __('evaluation.real_data') }}</option><option value="1" @if(request('simulation') === '1') selected @endif>{{ __('evaluation.simulation') }}</option></select></label>
<label>{{ __('rubric.title') }}<select name="rubric_id" class="form-control"><option value="">{{ __('evaluation.all') }}</option>@foreach($templates as $t)<option value="{{ $t->id }}" @if(request('rubric_id') == $t->id) selected @endif>{{ $t->name }} · v{{ $t->version }}</option>@endforeach</select></label>
<label>Vendor<select class="form-control" name="vendor_id"><option value="">{{ __('evaluation.all') }}</option>@foreach($vendors as $id=>$name)<option value="{{ $id }}" @if(request('vendor_id') == $id) selected @endif>{{ $name }}</option>@endforeach</select></label>
@foreach(['period_start','period_end'] as $key)<label>{{ __('rubric.'.$key) }}<input type="date" class="form-control" name="{{ $key }}" value="{{ request($key) }}"></label>@endforeach
@foreach(['office_id'=>[$offices,'office_area'],'department_id'=>[$departments,'department']] as $field=>[$options,$label])
<label>{{ __('rubric.'.$label) }}<select class="form-control" name="{{ $field }}"><option value="">{{ __('evaluation.all') }}</option>@foreach($options as $option)<option value="{{ $option->id }}" @if((string)request($field) === (string)$option->id) selected @endif>{{ $option->name }}</option>@endforeach</select></label>
@endforeach
@foreach(['kind'=>['goods','services'],'category'=>['excellent','good','fair','improve']] as $key=>$options)
<label>{{ $key === 'category' ? __('evaluation.category') : __('rubric.'.$key) }}<select class="form-control" name="{{ $key }}"><option value="">{{ __('evaluation.all') }}</option>@foreach($options as $value)<option value="{{ $value }}" @if(request($key)===$value) selected @endif>{{ $key === 'area' ? $value : ($key === 'kind' ? __('rubric.'.$value) : __('evaluation.'.$value)) }}</option>@endforeach</select></label>
@endforeach</div>
@include('admin.rubrics.errors')
<div class="filter-actions"><a href="{{ route('evaluations.reports',['tab'=>request('tab','results')]) }}" class="btn btn-outline-secondary">{{ __('evaluation.reset') }}</a><button class="btn btn-primary">{{ __('evaluation.filter') }}</button></div>
</form></div></div>
<p>{{ __('evaluation.ranking_help') }}</p>
@if(request('tab') === 'analysis')
<div class="card"><div class="card-body"><h3>{{ __('evaluation.distribution') }}</h3>
<p>{{ __('evaluation.distribution_help') }}</p>
@foreach(['excellent','good','fair','improve'] as $category)<div class="my-3"><strong>{{ __('evaluation.'.$category) }}: {{ $distribution[$category] ?? 0 }}</strong><progress aria-label="{{ __('evaluation.'.$category) }}" style="width:100%" value="{{ $distribution[$category] ?? 0 }}" max="{{ max(1,$distribution->sum()) }}">{{ $distribution[$category] ?? 0 }}</progress></div>@endforeach
</div></div>
<div class="card"><div class="card-body"><h3>{{ __('evaluation.weaknesses') }}</h3><div class="table-responsive"><table class="table table-striped report-table"><thead><tr><th>{{ __('rubric.title') }}</th><th>{{ __('evaluation.parameter') }}</th><th>{{ __('evaluation.score') }}</th></tr></thead><tbody>
@foreach($weaknesses as $item)<tr><td>{{ $item['template'] }}</td><td>{{ $item['title'] }}</td><td>{{ $item['average'] }}</td></tr>@endforeach</tbody></table></div></div></div>
<h3>{{ __('evaluation.trend') }}</h3>
@endif
<p class="text-muted">{{ __('evaluation.comparison_help') }}</p>
<div class="card"><div class="card-body"><div class="table-responsive"><table class="table table-striped report-table"><thead><tr><th>Vendor</th><th>{{ __('rubric.title') }}</th><th>{{ __('evaluation.period') }}</th><th>{{ __('evaluation.score') }}</th><th>{{ __('evaluation.category') }}</th><th>{{ __('evaluation.rank') }}</th><th>{{ __('evaluation.change') }}</th><th>{{ __('admin.Actions') }}</th></tr></thead><tbody>
@foreach($results as $f)<tr><td>{{ $f->vendor_name }}</td><td>{{ $f->template_name }} · v{{ $f->version }}</td><td>{{ $f->period_start }} – {{ $f->period_end }}</td><td>{{ $f->result['score'] ?? '—' }}</td><td>{{ $f->result['category'] ? __('evaluation.'.$f->result['category']) : __('evaluation.unscored') }}</td><td>{{ $f->rank ?? '—' }}</td><td>@if($f->delta !== null){{ $f->delta > 0 ? '+' : '' }}{{ $f->delta }}<small class="d-block">{{ $f->comparison_period }}</small>@else — @endif</td><td><button class="btn btn-outline-primary btn-sm" data-report-url="{{ route('evaluations.report',$f->id) }}">{{ __('evaluation.report') }}</button></td></tr>@endforeach
</tbody></table></div></div></div></div>
@include('admin.rubrics.report_modal')
@endsection
@push('scripts')
<script src="{{ asset('vendor/datatables/js/jquery.dataTables.min.js') }}"></script><script src="{{ asset('vendor/datatables/js/dataTables.bootstrap4.min.js') }}"></script>
<script>$(function(){$('.report-table').each(function(){$(this).DataTable({autoWidth:false,order:[],language:{emptyTable:@json(__('evaluation.empty')),search:@json(__('form_links.search')),lengthMenu:@json(__('form_links.length')),info:@json(__('form_links.info')),infoEmpty:@json(__('form_links.info_empty')),paginate:{previous:@json(__('form_links.previous')),next:@json(__('form_links.next'))}}});});});</script>
@endpush
