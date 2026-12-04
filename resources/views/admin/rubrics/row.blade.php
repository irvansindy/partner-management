<fieldset class="border rounded p-3 my-2" data-row @if($rubric->status !== 'draft') disabled @endif>
<div class="rubric-fields"><label>{{ __('rubric.parameter') }}<input required class="form-control" name="criteria[{{ $i }}][title]" value="{{ $row['title'] ?? '' }}"></label>
@foreach(['stage'=>$stages,'type'=>$types] as $key=>$choices)
<label>{{ __('rubric.'.$key) }}<select @if($key === 'type') data-type @endif class="form-control" name="criteria[{{ $i }}][{{ $key }}]">@foreach($choices as $choice)<option value="{{ $choice }}" {{ ($row[$key]??null)===$choice?'selected':'' }}>{{ __('rubric.'.$choice) }}</option>@endforeach</select></label>
@endforeach
@if($group === 'quantitative')
<label>{{ __('rubric.unit_label') }}<input class="form-control" name="criteria[{{ $i }}][unit]" value="{{ $row['unit']??'' }}"></label>
<label data-target>{{ __('rubric.target') }}<input class="form-control" type="number" step="any" name="criteria[{{ $i }}][target]" value="{{ $row['target']??'' }}"></label>
@endif
</div>
<div class="rubric-instructions"><label>{{ __('rubric.details') }}<textarea class="form-control" required name="criteria[{{ $i }}][details]">{{ $row['details']??'' }}</textarea><small data-rating-help class="text-muted">{{ __('rubric.anchors') }}</small></label>
</div>
@if($rubric->status==='draft')
<div class="rubric-actions">@foreach(['up','down','remove'] as $operation)<button type="button" class="btn btn-outline-secondary btn-sm" data-op="{{ $operation }}">{{ __('rubric.'.$operation) }}</button>@endforeach</div>
@endif
</fieldset>
