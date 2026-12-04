@extends('layouts.main')
@section('content')
<div class="container py-4"><h1>{{ __('rubric.forms') }}</h1>
@include('admin.rubrics.errors')
@can('vendor-evaluation.create')
<form class="card p-4 mb-3" method="post" action="{{ route('evaluations.store') }}">@csrf
<label>Vendor<select required name="vendor_id" class="form-control"><option value=""></option>
@foreach($vendors as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
<label>{{ __('rubric.title') }}<select required name="rubric_id" class="form-control"><option value=""></option>
@foreach($templates as $t)<option value="{{ $t->id }}">{{ $t->name }} · v{{ $t->version }} · {{ $t->area }} · {{ __('rubric.'.$t->kind) }}</option>@endforeach</select></label>
@foreach(['period_start','period_end'] as $key)<label>{{ __('rubric.'.$key) }}<input type="date" required class="form-control" name="{{ $key }}"></label>@endforeach
<button class="btn btn-primary">{{ __('rubric.submit_form') }}</button></form>@endcan
@forelse($forms as $f)<a class="list-group-item" href="{{ route('evaluations.show',$f->id) }}">#{{ $f->id }} · {{ $f->period_start }} – {{ $f->period_end }} · {{ __('rubric.'.$f->stage) }}</a>
@empty<p>{{ __('rubric.no_forms') }}</p>@endforelse
{{ $forms->links() }}</div>@endsection
