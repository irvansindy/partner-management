@extends('layouts.main')
@section('content')
@include('admin.rubrics.editor_styles')
<div class="container-fluid py-4 rubric-editor"><a href="{{ route('rubrics.index') }}">{{ __('rubric.title') }}</a>
<header class="rubric-heading"><div><h1>{{ $rubric->name }} · v{{ $rubric->version }}</h1>
<span class="badge badge-light">{{ __('rubric.'.$rubric->status) }}</span></div>
<form class="rubric-actions" method="post" action="{{ route('rubrics.change',$rubric) }}">@csrf
<button class="btn btn-outline-primary" name="action" value="clone">{{ __('rubric.clone') }}</button>
@if($rubric->status!=='archived')<button class="btn btn-outline-secondary" name="action" value="archive">{{ __('rubric.archive') }}</button>@endif
</form></header>

@include('admin.rubrics.errors')
<form method="post" action="{{ route('rubrics.change',$rubric) }}">@csrf
<div class="card rubric-card"><h2>{{ __('rubric.metadata') }}</h2><fieldset {{ $rubric->status==='draft'?'':'disabled' }}>
@include('admin.rubrics.metadata')
<h3 class="mt-4">{{ __('evaluation.scoring') }}</h3>
<p class="text-muted">{{ __('evaluation.scoring_help') }}</p>
@if(!$rubric->scoring_policy && $rubric->status !== 'draft')<p class="alert alert-info">{{ __('evaluation.unscored') }}</p>@endif
<div class="rubric-grid">
@foreach(['excellent','good','fair'] as $category)
<label>{{ __('evaluation.'.$category) }} ({{ __('evaluation.minimum') }})<input class="form-control" name="scoring_policy[{{ $category }}]" type="number" min="0" max="100" step="any" required value="{{ old('scoring_policy.'.$category, $rubric->scoring_policy[$category] ?? ($rubric->status === 'draft' ? ['excellent'=>90,'good'=>75,'fair'=>60][$category] : '')) }}"></label>
@endforeach
</div>
</fieldset></div>
<div class="card rubric-card"><h2>{{ __('rubric.parameters') }}</h2>
@if($rubric->status === 'draft')
<p class="text-muted">{{ __('rubric.publish_help') }}</p>
@endif
@php
    $groups = ['quantitative' => array_diff($types, ['narrative','rating']), 'qualitative' => ['narrative','rating']];
@endphp
<div id="rubric-stage-sections"></div>
<p id="rubric-stage-empty" class="text-muted">{{ __('rubric.choose_flow_first') }}</p>
@foreach($groups as $group => $choices)
<template id="rubric-row-{{ $group }}">@include('admin.rubrics.row', ['types'=>$choices, 'i'=>'INDEX', 'row'=>[]])</template>
@endforeach
@if($rubric->status==='draft')
<footer class="rubric-actions"><button class="btn btn-outline-primary" name="action" value="save">{{ __('rubric.save') }}</button>
<button class="btn btn-primary" name="action" value="publish">{{ __('rubric.publish') }}</button></footer>
@endif
</div></form>

@if(collect($rubric->criteria)->whereIn('type',['ratio','target','frequency','checklist'])->isNotEmpty())
<details class="card rubric-card" @if(session('rubric_preview')) open @endif><summary>{{ __('rubric.preview') }}</summary><form class="rubric-grid rubric-preview"  method="post" action="{{ route('rubrics.preview',$rubric) }}">@csrf
<label>{{ __('rubric.parameter') }}<select class="form-control" name="index">
@foreach($rubric->criteria as $idx=>$metric)
@if(in_array($metric['type'],['ratio','target','frequency','checklist']))
<option value="{{ $idx }}">{{ $metric['title'] }}</option>
@endif
@endforeach</select></label>
<label>{{ __('rubric.actual') }}<input class="form-control" type="number" step="any" min="0" required name="actual"></label>
<label>{{ __('rubric.base') }}<input class="form-control" type="number" step="any" name="base"></label>
<button class="btn btn-outline-primary">{{ __('rubric.preview') }}</button>
@if(session('rubric_preview'))<output class="rubric-wide">{{ session('rubric_preview') }}</output>@endif
</form></details>
@endif
</div>
@include('admin.rubrics.stage_editor_js')
@endsection
