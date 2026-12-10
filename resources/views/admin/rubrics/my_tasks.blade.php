@if(isset($evaluationTasks) && $evaluationTasks->isNotEmpty())
<section class="card mb-4">
<div class="card-header"><h3>{{ __('evaluation.my_tasks') }}</h3><p class="mb-0">{{ __('evaluation.task_help') }}</p></div>
<div class="card-body table-responsive"><table class="table table-striped">
<thead><tr><th>Vendor</th><th>{{ __('evaluation.period') }}</th><th>{{ __('rubric.stage_number',['number'=>'']) }}</th><th>{{ __('admin.Status') }}</th><th>{{ __('admin.Actions') }}</th></tr></thead>
<tbody>@foreach($evaluationTasks as $task)
@php $active = !$task->decision && $task->stage === $task->current_stage; @endphp
<tr><td>{{ $task->vendor_name }}</td><td>{{ $task->period_start }} – {{ $task->period_end }}</td>
<td>{{ str_starts_with($task->stage,'step_') ? __('rubric.stage_number',['number'=>substr($task->stage,5)]) : __('rubric.'.$task->stage) }}</td>
<td>{{ $task->decision ? __('rubric.'.$task->decision) : ($active ? __('rubric.your_assessment') : (in_array($task->current_stage,['approved','rejected']) ? __('rubric.evaluation_closed') : __('rubric.waiting_stage'))) }}</td>
<td><a class="btn btn-outline-primary btn-sm" href="{{ route('evaluations.show',$task->form_id) }}">{{ $active ? __('evaluation.assess_task') : __('evaluation.view_task') }}</a></td></tr>
@endforeach</tbody></table></div></section>
@endif
