@include('admin.rubrics.assessment_styles')
<div class="vendor-assessment">
@if($form->is_simulation ?? false)<p class="alert alert-info">{{ __('evaluation.simulation_notice') }}</p>@endif
@php
$closed = in_array($form->stage, ['approved','rejected']);
$status = str_starts_with($form->stage,'step_') ? __('rubric.stage_number',['number'=>substr($form->stage,5)]) : __('rubric.'.$form->stage);
@endphp
<header class="assessment-heading"><div><span class="assessment-eyebrow">{{ __('rubric.forms') }} #{{ $form->id }}</span><h1>{{ $vendor->name }}</h1><p>{{ $template->name }} · v{{ $template->version }}</p></div><span class="assessment-status assessment-status--{{ $closed ? $form->stage : 'pending' }}">{{ $status }}</span></header>
<div class="assessment-overview">
<div><span>{{ __('rubric.period_start') }}</span><strong>{{ \Carbon\Carbon::parse($form->period_start)->format('d M Y') }}</strong></div>
<div><span>{{ __('rubric.period_end') }}</span><strong>{{ \Carbon\Carbon::parse($form->period_end)->format('d M Y') }}</strong></div>
<div><span>{{ __('rubric.completed_reviews') }}</span><strong>{{ $reviews->whereNotNull('decision')->count() }} / {{ $reviews->count() }} PIC</strong></div>
</div>
<details class="assessment-share"><summary><i class="fas fa-link mr-2" aria-hidden="true"></i>{{ __('rubric.internal_link') }}</summary><div class="pt-3">@include('admin.rubrics.internal_link')</div></details>
@include('admin.rubrics.errors')
@foreach($reviews->groupBy('stage') as $stage => $stageReviews)
<section class="assessment-stage">
<div class="assessment-stage-heading"><h2>{{ str_starts_with($stage,'step_') ? __('rubric.stage_number',['number'=>substr($stage,5)]) : __('rubric.'.$stage) }}</h2><span>{{ $stageReviews->whereNotNull('decision')->count() }} / {{ $stageReviews->count() }} {{ __('rubric.completed') }}</span></div>
@foreach($stageReviews as $review)
@php $canAssess = !$review->decision && !$closed && $review->user_id == auth()->id() && $form->stage === $review->stage; @endphp
<article class="assessment-review {{ $canAssess ? 'assessment-review--active' : '' }}">
<header class="assessment-review-heading"><div><h3>{{ $review->name }}</h3>@if($canAssess)<p>{{ __('rubric.your_assessment') }}</p>@endif</div><span class="assessment-status assessment-status--{{ $review->decision ?? 'pending' }}">{{ $review->decision ? __('rubric.'.$review->decision) : __('rubric.waiting_review') }}</span></header>
@if($review->decision)
<dl class="assessment-results">@foreach(json_decode($review->answers,true) ?? [] as $index=>$answer)<div><dt>{{ $template->criteria[$index]['title'] ?? '—' }}</dt><dd>{{ $answer }}</dd></div>@endforeach</dl>
@elseif($canAssess)
<form method="post" action="{{ route('evaluations.decide',$form->id) }}">@csrf
@foreach(['quantitative','qualitative'] as $group)
@php $criteria = collect($template->criteria)->filter(fn ($row) => $row['stage'] === ($review->criteria_stage ?? $review->stage) && (in_array($row['type'], ['narrative','rating']) ? 'qualitative' : 'quantitative') === $group); @endphp
@if($criteria->isNotEmpty())
<div class="assessment-group"><h4>{{ __('rubric.'.$group) }}</h4>
@foreach($criteria as $i=>$row)
@php $fieldId = 'assessment-'.$review->id.'-'.$i; @endphp
<div class="assessment-field">
<label for="{{ $fieldId }}">{{ $row['title'] }} <span class="text-danger">*</span></label>
<div class="assessment-field-meta">{{ __('rubric.'.$row['type']) }}@if(!empty($row['unit'])) · {{ $row['unit'] }}@endif @if($row['type'] === 'target') · {{ __('rubric.target') }}: {{ $row['target'] }}@endif</div>
@if($row['type'] !== 'rating')<p id="{{ $fieldId }}-help" class="assessment-instructions">{{ $row['details'] }}</p>@endif
@if($row['type'] === 'narrative')
<textarea id="{{ $fieldId }}" aria-describedby="{{ $fieldId }}-help" class="form-control" rows="4" maxlength="4000" required name="answers[{{ $i }}]">{{ old('answers.'.$i) }}</textarea>
@elseif($row['type'] === 'rating')
<fieldset class="assessment-rating" aria-describedby="{{ $fieldId }}-description">
<legend class="sr-only">{{ $row['title'] }} — {{ __('rubric.rating') }}</legend>
<div class="assessment-stars">
@foreach(array_values(array_filter(array_map('trim',preg_split('/\R/u',$row['details'])),fn ($line)=>$line!=='')) as $score=>$description)
<input class="assessment-star-input" type="radio" id="{{ $fieldId }}-star-{{ $score+1 }}" name="answers[{{ $i }}]" value="{{ $score+1 }}" data-description="{{ $description }}" required @if((string)old('answers.'.$i)===(string)($score+1)) checked @endif>
<label class="assessment-star" for="{{ $fieldId }}-star-{{ $score+1 }}" title="{{ $score+1 }} — {{ $description }}"><span aria-hidden="true">★</span><span class="sr-only">{{ $score+1 }} — {{ $description }}</span></label>
@endforeach
</div>
<p id="{{ $fieldId }}-description" class="assessment-rating-description" aria-live="polite">{{ __('rubric.choose_star') }}</p>
</fieldset>

@else
<input id="{{ $fieldId }}" aria-describedby="{{ $fieldId }}-help" class="form-control assessment-number" required type="number" min="0" step="any" name="answers[{{ $i }}]" value="{{ old('answers.'.$i) }}" placeholder="{{ __('rubric.actual') }}">
@endif
</div>
@endforeach</div>
@endif
@endforeach
<footer class="assessment-actions"><button type="submit" class="btn btn-outline-danger" name="decision" value="rejected">{{ __('rubric.reject') }}</button><button type="submit" class="btn btn-primary" name="decision" value="approved"><i class="fas fa-check mr-1" aria-hidden="true"></i>{{ __('rubric.approve') }}</button></footer>
</form>
@else
<p class="assessment-waiting">{{ $closed ? __('rubric.evaluation_closed') : ($form->stage === $review->stage ? __('rubric.waiting_pic') : __('rubric.waiting_stage')) }}</p>
@endif
</article>
@endforeach
</section>
@endforeach
</div>

<script>
(function () {
 document.querySelectorAll('.assessment-rating:not([data-ready])').forEach(function (rating) {
  rating.dataset.ready = 'true';
  const inputs = Array.from(rating.querySelectorAll('input'));
  const labels = Array.from(rating.querySelectorAll('.assessment-star'));
  function paint(value) { labels.forEach((label, index) => label.classList.toggle('is-filled', index < value)); }
  function update() {
   const selected = inputs.find(input => input.checked);
   paint(selected ? Number(selected.value) : 0);
   rating.querySelector('.assessment-rating-description').textContent = selected ? selected.value + '/5 — ' + selected.dataset.description : @json(__('rubric.choose_star'));
  }
  inputs.forEach(input => input.addEventListener('change', update));
  labels.forEach((label,index) => label.addEventListener('mouseenter', () => paint(index+1)));
  rating.querySelector('.assessment-stars').addEventListener('mouseleave', update);
  update();
 });
})();
</script>
