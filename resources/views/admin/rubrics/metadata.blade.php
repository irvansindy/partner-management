<div class="row rubric-metadata">
<label class="col-md-6">{{ __('rubric.name') }}<input class="form-control" name="name" required maxlength="255" value="{{ old('name',$rubric->name ?? '') }}"></label>
@foreach(['office_id'=>[$offices,'office_area'],'department_id'=>[$departments,'department']] as $field=>[$options,$label])
<label class="col-md-6">{{ __('rubric.'.$label) }}<select required class="form-control" name="{{ $field }}"><option value="">{{ __('rubric.choose_master') }}</option>
@foreach($options as $option)<option value="{{ $option->id }}" @if((string)old($field,$rubric->$field ?? '') === (string)$option->id) selected @endif>{{ $option->name }}</option>@endforeach
</select></label>
@endforeach
<label class="col-md-6">{{ __('rubric.kind') }}<select class="form-control" name="kind">@foreach(['goods','services'] as $choice)<option value="{{ $choice }}" @if(old('kind',$rubric->kind ?? '') === $choice) selected @endif>{{ __('rubric.'.$choice) }}</option>@endforeach</select></label>
</div>
@if(isset($rubric) && !$rubric->office_id)<p class="text-muted mt-2">{{ __('rubric.legacy_area') }}: {{ $rubric->area }}</p>@endif

<label class="d-block mt-3">{{ __('rubric.selected_flow') }}
<select required class="form-control" name="approval_flow_id">
<option value="">{{ __('rubric.choose_flow') }}</option>
@foreach($approvalFlows as $flow)
<option value="{{ $flow->id }}" {{ (string)old('approval_flow_id',$rubric->approval_flow_id ?? '') === (string)$flow->id ? 'selected' : '' }}>{{ $flow->name }}</option>
@endforeach
</select>
<small class="text-muted">{{ __('rubric.flow_help') }}</small>
</label>
