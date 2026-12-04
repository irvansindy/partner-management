@extends('layouts.main')
@section('content')
<div class="container py-4"><a href="{{ route('evaluations.index') }}">{{ __('rubric.forms') }}</a>
<h1>{{ $vendor->name }}</h1><p>{{ $template->name }} · v{{ $template->version }} · {{ $form->period_start }} – {{ $form->period_end }} · {{ str_starts_with($form->stage, 'step_') ? __('approval.Steps').' '.substr($form->stage, 5) : __('rubric.'.$form->stage) }}</p>
@include('admin.rubrics.errors')
@foreach($reviews as $review)
<div class="card p-3 mb-3"><h2>{{ str_starts_with($review->stage, 'step_') ? __('approval.Steps').' '.substr($review->stage, 5) : __('rubric.'.$review->stage) }} · {{ $review->name }}</h2>
@if($review->decision)
<strong>{{ __('rubric.'.$review->decision) }}</strong>
@foreach(json_decode($review->answers,true) as $index=>$answer)<p>{{ $template->criteria[$index]['title'] }} · {{ $answer }}</p>@endforeach
@elseif($review->user_id == auth()->id() && $form->stage === $review->stage)
<form method="post" action="{{ route('evaluations.decide',$form->id) }}">@csrf
@foreach($template->criteria as $i=>$row)
@if($row['stage']===($review->criteria_stage ?? $review->stage))
<label class="d-block">{{ $row['title'] }} · {{ __('rubric.'.$row['type']) }} {{ $row['unit'] ?? '' }}
<small class="d-block" style="white-space:pre-line">{{ $row['details'] }}</small>
@if($row['type']==='narrative')<textarea class="form-control" required name="answers[{{ $i }}]">{{ old('answers.'.$i) }}</textarea>
@else<input class="form-control" required type="number" step="{{ $row['type']==='rating'?'1':'any' }}" name="answers[{{ $i }}]" value="{{ old('answers.'.$i) }}">@endif
</label>@endif
@endforeach
<button class="btn btn-success" name="decision" value="approved">{{ __('rubric.approve') }}</button>
<button class="btn btn-outline-danger" name="decision" value="rejected">{{ __('rubric.reject') }}</button></form>
@endif</div>@endforeach</div>@endsection
