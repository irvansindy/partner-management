@extends('layouts.main')
@section('content')
<div class="container py-4">
@can('vendor-evaluation.view')
<a href="{{ route('evaluations.index') }}">{{ __('rubric.forms') }}</a>
@else
<a href="{{ url('admin/approvals/my/pending') }}">{{ __('admin.My Pending Approvals') }}</a>
@endcan
@include('admin.rubrics.evaluation_content')
</div>
@endsection
