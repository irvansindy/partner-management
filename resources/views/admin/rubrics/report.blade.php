<!doctype html><html lang="{{ app()->getLocale() }}"><head><meta charset="utf-8"><title>{{ __('evaluation.report') }} #{{ $form->id }}</title>
<style>.vendor-report{font-family:DejaVu Sans,sans-serif;color:#263247;font-size:14px}.vendor-report h1{font-size:22px}.vendor-report h2{font-size:16px;margin-top:28px}.vendor-report table{border-collapse:collapse;width:100%;margin:16px 0}.vendor-report th,.vendor-report td{border:1px solid #ddd;padding:9px;text-align:left;vertical-align:top}.vendor-report th{background:#f1f0fa}.vendor-report p{line-height:1.6}.vendor-report .notes{white-space:pre-wrap;overflow-wrap:anywhere}</style></head><body><div class="vendor-report">
<h1>{{ __('evaluation.report') }} #{{ $form->id }}</h1>
@if($form->is_simulation ?? false)<p><strong>{{ __('evaluation.simulation_notice') }}</strong></p>@endif
@php $stageLabel = fn($stage) => str_starts_with($stage, 'step_') ? __('rubric.stage_number', ['number'=>substr($stage,5)]) : __('rubric.'.$stage); @endphp
<h2>{{ $vendor->name }}</h2><p>{{ $template->name }} · v{{ $template->version }} · {{ $template->area }} · {{ __('rubric.'.$template->kind) }}<br>{{ $form->period_start }} – {{ $form->period_end }}</p>
<p>{{ __('rubric.department') }}: {{ $template->department_name ?? '—' }}</p>
<p>{{ $result['final'] ? __('evaluation.final') : __('evaluation.temporary') }} · {{ str_starts_with($form->stage,'step_') ? __('rubric.stage_number',['number'=>substr($form->stage,5)]) : __('rubric.'.$form->stage) }}</p>
@if($result['score'] !== null)
<h2>{{ __('evaluation.score') }}: {{ $result['score'] }} · {{ __('evaluation.'.$result['category']) }}</h2>
<p><strong>{{ __('evaluation.recommendation') }}</strong><br>{{ __('evaluation.recommend_'.$result['category']) }}<br>{{ __('evaluation.recommend_help') }}</p>
@else<p>{{ __('evaluation.unscored') }}</p>@endif
<p>{{ __('evaluation.scoring_help') }}</p>
@if($result['score'] !== null)
@php $ordered = collect($result['parameters'])->filter(fn($p) => $p['score'] !== null)->sortBy('score'); @endphp
<p><strong>{{ __('evaluation.lowest_parameter') }}:</strong> {{ $ordered->first()['criterion']['title'] }} ({{ $ordered->first()['score'] }})<br>
<strong>{{ __('evaluation.highest_parameter') }}:</strong> {{ $ordered->last()['criterion']['title'] }} ({{ $ordered->last()['score'] }})</p>
@endif
<table><thead><tr><th>{{ __('evaluation.parameter') }}</th><th>{{ __('evaluation.actual') }}</th><th>{{ __('evaluation.weight') }}</th><th>{{ __('evaluation.score') }}</th></tr></thead><tbody>
@foreach($result['parameters'] as $parameter)
<tr><td>{{ $parameter['criterion']['title'] }}<br>{{ $stageLabel($parameter['criterion']['stage']) }}<br>{{ __('rubric.'.$parameter['criterion']['type']) }}
@if(isset($parameter['criterion']['score_target']))<br>{{ __('evaluation.score_target') }}: {{ $parameter['criterion']['score_target'] }} {{ $parameter['criterion']['unit'] ?? '' }}<br>{{ __('evaluation.'.$parameter['criterion']['direction']) }}@endif</td>
<td>@foreach($parameter['answers'] as $answer)<div class="notes"><strong>{{ $answer['name'] }}</strong>: {{ $answer['value'] ?? '—' }}</div>@endforeach</td><td>{{ $parameter['criterion']['type'] === 'narrative' ? __('evaluation.not_scored') : ($parameter['criterion']['weight'] ?? __('evaluation.not_configured')) }}</td><td>{{ $parameter['score'] ?? ($parameter['criterion']['type'] === 'narrative' ? __('evaluation.not_scored') : '—') }}</td></tr>
@endforeach</tbody></table>
<h2>{{ __('evaluation.decision') }}</h2><table><thead><tr><th>{{ __('rubric.stage_number',['number'=>'']) }}</th><th>{{ __('evaluation.reviewer') }}</th><th>{{ __('evaluation.decision') }}</th><th>{{ __('evaluation.date') }}</th></tr></thead><tbody>
@foreach($reviews as $review)<tr><td>{{ $stageLabel($review->stage) }}</td><td>{{ $review->name }}<br>{{ $review->division_name ?? '—' }} / {{ $review->department_name ?? '—' }}</td><td>{{ $review->decision ? __('rubric.'.$review->decision) : __('rubric.waiting_review') }}</td><td>{{ $review->decided_at ?? '—' }}</td></tr>@endforeach
</tbody></table></div></body></html>
