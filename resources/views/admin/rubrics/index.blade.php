@extends('layouts.main')
@section('content')
<div class="container-fluid py-4">
<h1>{{ __('rubric.title') }}</h1>
<div class="card p-4 mb-3">
@include('admin.rubrics.errors')
<form method="POST" action="{{ route('rubrics.create') }}">@csrf
@include('admin.rubrics.metadata')
<button class="btn btn-primary">{{ __('rubric.create') }}</button>
</form></div>
<div class="list-group">
@foreach($templates as $item)
<a class="list-group-item" href="{{ route('rubrics.edit',$item) }}">{{ $item->name }} · v{{ $item->version }} · {{ __('rubric.'.$item->status) }} · {{ $item->area }}</a>
@endforeach
</div>{{ $templates->links() }}
</div>
@endsection
