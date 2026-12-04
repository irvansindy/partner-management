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
</fieldset></div>
<div class="card rubric-card"><h2>{{ __('rubric.parameters') }}</h2>
@if($rubric->status === 'draft')
<p class="text-muted">{{ __('rubric.publish_help') }}</p>
@endif
@php
    $groups = ['quantitative' => array_diff($types, ['narrative','rating']), 'qualitative' => ['narrative','rating']];
    $rows = collect(old('criteria', $rubric->criteria));
    $active = old('parameter_tab') === 'qualitative' ? 'qualitative' : 'quantitative';
@endphp
<input type="hidden" name="parameter_tab" value="{{ $active }}">
<div class="rubric-tabs mb-3" role="tablist" aria-label="{{ __('rubric.parameter') }}">
@foreach($groups as $group=>$choices)
<button type="button" role="tab" id="tab-{{ $group }}" aria-controls="panel-{{ $group }}" aria-selected="{{ $active === $group ? 'true' : 'false' }}" tabindex="{{ $active === $group ? 0 : -1 }}" class="nav-link {{ $active === $group ? 'active' : '' }}">{{ __('rubric.'.$group) }}</button>
@endforeach
</div>
@foreach($groups as $group=>$choices)
<section id="panel-{{ $group }}" role="tabpanel" aria-labelledby="tab-{{ $group }}" @if($active !== $group) hidden @endif>
<div data-list>
@foreach($rows->whereIn('type',$choices) as $i=>$row)
@include('admin.rubrics.row',['types'=>$choices])
@endforeach
</div>
<p class="rubric-empty">{{ __('rubric.empty_'.$group) }}</p>
@if($rubric->status==='draft')
<template>@include('admin.rubrics.row',['types'=>$choices,'i'=>'INDEX','row'=>[]])</template>
<button type="button" class="btn btn-outline-primary mb-3" data-add>{{ __('rubric.add_'.$group) }}</button>
@endif
</section>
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
<script>
(() => {
 const tabs = Array.from(document.querySelectorAll('button[aria-controls^="panel-"]'));
 const form = tabs[0].form;
 function activate(tab) {
   tabs.forEach(item => {
     const selected = item === tab;
     document.getElementById(item.getAttribute('aria-controls')).hidden = !selected;
     item.classList.toggle('active', selected);
     item.setAttribute('aria-selected', String(selected));
     item.tabIndex = selected ? 0 : -1;
   });
   form.elements.parameter_tab.value = tab.id.slice(4);
 }
 tabs.forEach((tab,index) => {
   tab.onclick = () => activate(tab);
   tab.onkeydown = event => {
     const next = {ArrowRight:1-index, ArrowLeft:1-index, Home:0, End:1}[event.key];
     if (next === undefined) return;
     event.preventDefault();
     activate(tabs[next]);
     tabs[next].focus();
   };
 });
 form.addEventListener('invalid', event => {
   const panel = event.target.closest('[role="tabpanel"]');
   if (panel && form.querySelector('input:invalid,select:invalid,textarea:invalid') === event.target) activate(document.getElementById(panel.getAttribute('aria-labelledby')));
 }, true);
 function renumber() {
   form.querySelectorAll('[data-row]').forEach((row,index) => row.querySelectorAll('[name]').forEach(input => {
     input.name = input.name.replace(/^criteria\[[^\]]+\]/, 'criteria['+index+']');
   }));
 }
 form.querySelectorAll('[role="tabpanel"]').forEach(panel => {
   const list = panel.querySelector('[data-list]');
   const add = panel.querySelector('[data-add]');
   function showTypeFields(row) {
     const type = row.querySelector('[data-type]').value;
     const target = row.querySelector('[data-target]');
     if (target) {
       target.hidden = type !== 'target';
       target.querySelector('input').disabled = target.hidden;
       target.querySelector('input').required = !target.hidden;
     }
     row.querySelector('[data-rating-help]').hidden = type !== 'rating';
   }
   list.querySelectorAll('[data-row]').forEach(showTypeFields);
   list.addEventListener('change', event => {
     if (event.target.matches('[data-type]')) showTypeFields(event.target.closest('[data-row]'));
   });
   if (!add) return;
   add.onclick = () => {
     list.append(panel.querySelector('template').content.cloneNode(true));
     showTypeFields(list.lastElementChild);
     renumber();
     list.lastElementChild.querySelector('input').focus();
   };
   list.onclick = event => {
     const row = event.target.closest('[data-row]');
     switch (event.target.dataset.op) {
       case 'remove': row.remove(); break;
       case 'up': if (row.previousElementSibling) list.insertBefore(row,row.previousElementSibling); break;
       case 'down': if (row.nextElementSibling) list.insertBefore(row.nextElementSibling,row); break;
       default: return;
     }
     renumber();
   };
 });
})();
</script>
@endsection
