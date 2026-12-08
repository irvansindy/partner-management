@extends('layouts.main')
@section('content')
<div class="container py-4"><a href="{{ route('evaluations.index') }}">{{ __('rubric.forms') }}</a>
@include('admin.rubrics.evaluation_content')
</div>
@endsection
