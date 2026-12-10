<fieldset class="border rounded p-3 my-2" data-row @if($rubric->status !== 'draft') disabled @endif>
<div class="rubric-fields"><label>{{ __('rubric.parameter') }}<input required class="form-control" name="criteria[{{ $i }}][title]" value="{{ $row['title'] ?? '' }}"></label>
<input type="hidden" name="criteria[{{ $i }}][stage]" value="{{ $stageKey ?? $row['stage'] ?? '' }}">
<label>{{ __('rubric.type') }}<select data-type class="form-control" name="criteria[{{ $i }}][type]">@foreach($types as $choice)<option value="{{ $choice }}" {{ ($row['type']??null)===$choice?'selected':'' }}>{{ __('rubric.'.$choice) }}</option>@endforeach</select></label>
@if($group === 'quantitative')
<label>{{ __('rubric.unit_label') }}<input data-unit class="form-control" maxlength="60" name="criteria[{{ $i }}][unit]" value="{{ $row['unit']??'' }}"><small data-unit-help class="text-muted d-block"></small></label>
<label data-target>{{ __('rubric.target') }}<input class="form-control" type="number" step="any" name="criteria[{{ $i }}][target]" value="{{ $row['target']??'' }}"></label>
@endif
</div>
<div class="rubric-fields" data-scoring>
<label>{{ __('evaluation.weight') }}<input type="number" min="0.01" max="1000" step="any" class="form-control" name="criteria[{{ $i }}][weight]" value="{{ $row['weight'] ?? '' }}"></label>
@if($group === 'quantitative')
<label>{{ __('evaluation.direction') }}<select class="form-control" name="criteria[{{ $i }}][direction]"><option value="higher">{{ __('evaluation.higher') }}</option><option value="lower">{{ __('evaluation.lower') }}</option></select></label>
<label>{{ __('evaluation.score_target') }}<input type="number" min="0.0001" step="any" class="form-control" name="criteria[{{ $i }}][score_target]" value="{{ $row['score_target'] ?? '' }}"></label>
@endif
</div>
<div class="rubric-instructions"><label data-details-label>{{ __('rubric.details') }}<textarea class="form-control" required name="criteria[{{ $i }}][details]">{{ $row['details']??'' }}</textarea><small data-rating-help class="text-muted">{{ __('rubric.anchors') }}</small></label>
<div data-rating-fields hidden>
@foreach(range(1,5) as $score)
<label class="d-block mb-2">{{ __('rubric.rating_description', ['score'=>$score]) }}<input data-rating-score="{{ $score }}" class="form-control" maxlength="750" disabled></label>
@endforeach
</div>
</div>
@if($rubric->status==='draft')
<div class="rubric-actions">@foreach(['up','down','remove'] as $operation)<button type="button" class="btn btn-outline-secondary btn-sm" data-op="{{ $operation }}">{{ __('rubric.'.$operation) }}</button>@endforeach</div>
@endif
</fieldset>
