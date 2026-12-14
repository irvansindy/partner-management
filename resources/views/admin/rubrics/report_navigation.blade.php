<style>
.evaluation-navigation{margin-bottom:24px;overflow-x:auto}
.evaluation-navigation .nav-tabs{display:flex;flex-direction:row;flex-wrap:nowrap;justify-content:flex-start;gap:4px;width:100%;margin:0;padding:0;list-style:none;border-bottom:1px solid #dfe1eb!important}
.evaluation-navigation .nav-item{flex:0 0 auto;float:none;margin:0;list-style:none}
.evaluation-navigation .nav-link{display:block;width:auto;height:auto;padding:12px 18px;line-height:1.5;font-size:14px;text-transform:none;white-space:nowrap;border:1px solid transparent!important;border-bottom:3px solid transparent!important;border-radius:6px 6px 0 0;color:#596477;text-align:left}
.evaluation-navigation .nav-link.active{color:#5942ce!important;background:#fff!important;border-color:#dfe1eb!important;border-bottom-color:#674aee!important;font-weight:600}
.evaluation-navigation .nav-link:hover{color:#5942ce;background:#f0eefb!important}
.evaluation-navigation .nav-link:focus-visible{outline:2px solid #674aee;outline-offset:-3px}
.evaluation-navigation .indicator{display:none!important}
@media(max-width:575px){.evaluation-navigation .nav-link{padding:10px 12px}}
</style>
@php
$evaluationQuery = request()->only(['simulation','rubric_id','period_start','period_end','office_id','department_id','kind','vendor_id','category']);
$evaluationTabs = [
    ['list',route('evaluations.index'),request()->routeIs('evaluations.index')],
    ['results',route('evaluations.reports',array_merge($evaluationQuery,['tab'=>'results'])),request()->routeIs('evaluations.reports') && request('tab') !== 'analysis'],
    ['analysis',route('evaluations.reports',array_merge($evaluationQuery,['tab'=>'analysis'])),request()->routeIs('evaluations.reports') && request('tab') === 'analysis'],
];
@endphp
<nav class="evaluation-navigation" aria-label="{{ __('rubric.forms') }}">
<ul class="nav nav-tabs">
@foreach($evaluationTabs as [$label,$url,$active])
<li class="nav-item"><a class="nav-link {{ $active ? 'active' : '' }}" @if($active) aria-current="page" @endif href="{{ $url }}">{{ __('evaluation.'.$label) }}</a></li>
@endforeach
</ul>
</nav>
