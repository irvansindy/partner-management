<div class="row rubric-metadata">
<label class="col-md-6">{{ __('rubric.name') }}<input class="form-control" name="name" required maxlength="255" value="{{ old('name',$rubric->name ?? '') }}"></label>
@foreach(['area'=>['Sales','Factory','ICT','HR'],'kind'=>['goods','services']] as $field=>$choices)
<label class="col-md-3">{{ __('rubric.'.$field) }}<select class="form-control" name="{{ $field }}">
@foreach($choices as $choice)<option value="{{ $choice }}" {{ old($field,isset($rubric)?$rubric->$field:null)===$choice?'selected':'' }}>{{ $field==='area'?$choice:__('rubric.'.$choice) }}</option>@endforeach
</select></label>
@endforeach</div>

<label class="d-block mt-3">{{ __('rubric.selected_flow') }}
<select required class="form-control" name="approval_flow_id">
<option value="">{{ __('rubric.choose_flow') }}</option>
@foreach($approvalFlows as $flow)
<option value="{{ $flow->id }}" {{ (string)old('approval_flow_id',$rubric->approval_flow_id ?? '') === (string)$flow->id ? 'selected' : '' }}>{{ $flow->name }}</option>
@endforeach
</select>
<small class="text-muted">{{ __('rubric.flow_help') }}</small>
</label>
