@extends('layouts.main')
@section('content')
<div class="container py-4">
<a href="{{ route('approval-setting') }}">{{ __('approval.Master Approval') }}</a>
<h1>{{ __('rubric.flow_title') }}</h1>
@include('admin.rubrics.errors')
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
<form class="card p-4 mb-3" method="post" action="{{ route('evaluations.configure') }}">@csrf
@foreach(['office_id'=>$offices,'department_id'=>$departments,'unit'=>$users,'manager'=>$users,'director'=>$users] as $key=>$choices)
<label>{{ __('rubric.'.$key) }}
<select required class="form-control" name="{{ $key === 'unit' ? 'unit[]' : $key }}" @if($key==='unit') multiple @endif>
@if($key !== 'unit')<option value=""></option>@endif
@foreach($choices as $id=>$name)<option value="{{ $id }}" {{ in_array($id,(array)old($key,[]))?'selected':'' }}>{{ $name }}</option>@endforeach
</select></label>
@endforeach
<button class="btn btn-primary">{{ __('rubric.save_flow') }}</button></form>
@foreach($flows as $flow)
<div class="card p-3 mb-2"><strong>{{ $offices[$flow->office_id] ?? '—' }} · {{ $departments[$flow->department_id] ?? '—' }}</strong>
@foreach(json_decode($flow->reviewers,true) as $stage=>$ids)<div>{{ __('rubric.'.$stage) }} · {{ collect($ids)->map(fn($id)=>$users[$id] ?? '—')->implode(', ') }}</div>@endforeach
</div>@endforeach
</div>@endsection
