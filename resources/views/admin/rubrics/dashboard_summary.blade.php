@if($vendorEvaluationSummary)
<style>
.evaluation-overview .evaluation-overview-heading{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}
.evaluation-overview .evaluation-overview-heading h2{margin:0}
.evaluation-overview .evaluation-counts{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:20px;margin:0 0 24px;padding-bottom:24px;border-bottom:1px solid #e3e8ef}
.evaluation-overview .evaluation-counts dt{font-size:14px;color:#596477;font-weight:500}.evaluation-overview .evaluation-counts dd{font-size:28px;font-weight:700;color:#202638;margin:4px 0 0}
.evaluation-overview .evaluation-distribution{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:20px;margin:16px 0}
.evaluation-overview .evaluation-distribution label{position:static!important;display:flex;justify-content:space-between;transform:none!important;font-size:14px;margin-bottom:8px}
.evaluation-overview progress{display:block;width:100%;height:10px;accent-color:#6558d3}
.evaluation-overview h3{font-size:16px;font-weight:600}.evaluation-overview .evaluation-notice{padding:16px;background:#f6f7fa;border-radius:6px;line-height:1.6}
.evaluation-overview summary{cursor:pointer;line-height:1.6}.evaluation-overview .evaluation-score-table{width:100%;margin:12px 0}.evaluation-overview .evaluation-score-table td{padding:10px 8px;border-bottom:1px solid #e3e8ef;vertical-align:top}.evaluation-overview .evaluation-score-table small{display:block;color:#596477}
@media(max-width:767px){.evaluation-overview .evaluation-counts,.evaluation-overview .evaluation-distribution{grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}}
</style>
<section class="dashboard-panel evaluation-overview mb-4">
<header class="dashboard-panel-header evaluation-overview-heading"><h2>{{ __('evaluation.dashboard') }}</h2><a class="btn btn-outline-primary btn-sm" href="{{ route('evaluations.reports') }}">{{ __('evaluation.view_all') }}</a></header>
<div class="dashboard-panel-body">
<dl class="evaluation-counts">
@foreach(['count'=>'evaluated','final_count'=>'final_evaluations','scored_count'=>'scored_evaluations','unscored_count'=>'unscored_evaluations'] as $key=>$label)
<div><dt>{{ __('evaluation.'.$label) }}</dt><dd>{{ $vendorEvaluationSummary[$key] }}</dd></div>
@endforeach
</dl>
@if($vendorEvaluationSummary['unscored_count'] > 0)
<p class="evaluation-notice">{{ __('evaluation.unscored_summary',['count'=>$vendorEvaluationSummary['unscored_count']]) }}</p>
@endif
@if($vendorEvaluationSummary['scored_count'] > 0)
<h3>{{ __('evaluation.distribution') }}</h3>
<p class="text-muted">{{ __('evaluation.distribution_basis',['count'=>$vendorEvaluationSummary['scored_count']]) }}</p>
<div class="evaluation-distribution">
@foreach(['excellent','good','fair','improve'] as $category)
@php $amount = $vendorEvaluationSummary['distribution'][$category] ?? 0; $percentage = round($amount / $vendorEvaluationSummary['scored_count'] * 100); @endphp
<div><label for="evaluation-category-{{ $category }}"><span>{{ __('evaluation.'.$category) }}</span><strong>{{ $amount }} ({{ $percentage }}%)</strong></label><progress id="evaluation-category-{{ $category }}" value="{{ $amount }}" max="{{ $vendorEvaluationSummary['scored_count'] }}">{{ $percentage }}%</progress></div>
@endforeach
</div>
<p class="text-muted">{{ __('evaluation.dashboard_help') }}</p>
@forelse($vendorEvaluationSummary['groups'] as $group)
<details class="border rounded p-3 mb-3" @if($loop->first) open @endif><summary>{{ $group['sample']->template_name }} · v{{ $group['sample']->version }}<br><span class="text-muted">{{ $group['sample']->period_start }} – {{ $group['sample']->period_end }}</span></summary>
<div class="row mt-3">@foreach(['best','attention'] as $key)<div class="col-md-6"><h3>{{ __('evaluation.'.$key) }}</h3><table class="evaluation-score-table"><tbody>@foreach($group[$key] as $f)<tr><td>{{ $f->vendor_name }}<small>{{ __('evaluation.'.$f->result['category']) }}</small></td><td class="text-right"><strong>{{ $f->result['score'] }}/100</strong></td></tr>@endforeach</tbody></table></div>@endforeach</div></details>
@empty
@endforelse
@elseif($vendorEvaluationSummary['final_count'] === 0)
<p class="evaluation-notice mb-0">{{ __('evaluation.no_final_summary') }}</p>
@endif
</div></section>
@elseif(auth()->user()->can('vendor-evaluation.view'))
<section class="card my-4"><div class="card-body"><h3>{{ __('evaluation.dashboard') }}</h3><p class="mb-0">{{ __('evaluation.summary_unavailable') }}</p></div></section>
@endif
