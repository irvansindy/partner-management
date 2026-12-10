@if($vendorEvaluationSummary)
<section class="card my-4"><div class="card-body"><div class="d-flex justify-content-between flex-wrap"><h3>{{ __('evaluation.dashboard') }}</h3><a href="{{ route('evaluations.reports') }}">{{ __('evaluation.view_all') }}</a></div>
<p>{{ __('evaluation.evaluated') }}: <strong>{{ $vendorEvaluationSummary['count'] }}</strong></p>
<p class="text-muted">{{ __('evaluation.distribution_help') }}</p>
<div class="row">@foreach(['excellent','good','fair','improve'] as $category)<div class="col-sm-3 mb-2">{{ __('evaluation.'.$category) }}: <strong>{{ $vendorEvaluationSummary['distribution'][$category] ?? 0 }}</strong></div>@endforeach</div>
<p class="text-muted">{{ __('evaluation.dashboard_help') }}</p>
@forelse($vendorEvaluationSummary['groups'] as $group)
<details class="border rounded p-3 mb-3"><summary>{{ $group['sample']->template_name }} · v{{ $group['sample']->version }} · {{ $group['sample']->period_start }} – {{ $group['sample']->period_end }}</summary>
<div class="row mt-3">@foreach(['best','attention'] as $key)<div class="col-md-6"><h4>{{ __('evaluation.'.$key) }}</h4><ol>@foreach($group[$key] as $f)<li>{{ $f->vendor_name }}: <strong>{{ $f->result['score'] }}/100</strong> · {{ __('evaluation.'.$f->result['category']) }}</li>@endforeach</ol></div>@endforeach</div></details>
@empty<p>{{ __('evaluation.empty') }}</p>@endforelse
</div></section>
@endif
