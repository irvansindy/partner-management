@extends('layouts.main')

@section('content')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('vendor/datatables/css/dataTables.bootstrap4.min.css') }}">
        @include('admin.form_links._alpha_styles')
        <style>
            .observability-page { padding-bottom: 42px; }
            .observability-page .page-heading { align-items: flex-start; flex-direction: column; gap: 6px; justify-content: flex-start; }
            .observability-page .page-heading p { max-width: 760px; }
            .observability-panel { margin-bottom: 18px; }
            .observability-card-header { min-width: 0; padding: 12px 24px; }
            .observability-tabs { display: flex; gap: 6px; min-width: 0; overflow-x: auto; }
            .observability-tabs a { border-radius: 6px; color: #55596a; flex: 0 0 auto; padding: 9px 13px; text-decoration: none; }
            .observability-tabs a[aria-current="page"] { background: var(--form-link-primary-soft); color: var(--form-link-primary); font-weight: 700; }
            .observability-tabs a:focus-visible, .observability-page button:focus-visible, .observability-page input:focus-visible { outline: 2px solid var(--form-link-primary); outline-offset: 2px; }
            .observability-filter { align-items: start; display: grid; gap: 16px; grid-template-columns: repeat(4, minmax(130px, 1fr)); }
            .observability-filter label { color: #54596b; display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; }
            .observability-filter .form-control { min-width: 0; }
            .observability-filter__actions { border-top: 1px solid var(--form-link-border); display: flex; gap: 10px; grid-column: 1 / -1; justify-content: flex-end; padding-top: 16px; }
            .observability-filter__actions .btn { align-items: center; border-radius: 8px; display: inline-flex; font-weight: 600; gap: 7px; justify-content: center; min-height: 44px; padding: 10px 14px; white-space: nowrap; }
            .observability-table-wrap { overflow: hidden; padding: 0 24px; }
            .observability-table { margin: 0; min-width: 920px; }
            .observability-page .observability-table thead th,
            .observability-page .dataTables_scrollHead table.dataTable thead th { background: #f3f4fb; border-bottom: 1px solid #dfe2ef; box-sizing: border-box !important; color: #55596a; font-size: 12px; font-weight: 700; height: 48px !important; letter-spacing: .035em; line-height: normal !important; max-height: 48px !important; min-height: 48px !important; padding: 0 28px 0 12px !important; text-transform: uppercase; vertical-align: middle; white-space: nowrap; }
            .observability-page .observability-table thead th:before,
            .observability-page .observability-table thead th:after { bottom: 50% !important; transform: translateY(50%); }
            .observability-table thead th.sorting, .observability-table thead th.sorting_asc, .observability-table thead th.sorting_desc { cursor: pointer; }
            .observability-table thead th.sorting:hover, .observability-table thead th.sorting_asc, .observability-table thead th.sorting_desc { color: var(--form-link-primary); }
            .observability-table tbody td { border-color: #eceef4; color: #343747; font-size: 13px; line-height: 1.5; max-width: 340px; overflow-wrap: anywhere; padding: 13px 14px; vertical-align: top; }
            .observability-table tbody tr:nth-child(even) { background: #fafbfe; }
            .observability-table tbody tr:hover { background: #f5f6fc; }
            .observability-table tbody td:first-child { color: #666b7d; font-variant-numeric: tabular-nums; white-space: nowrap; }
            .observability-table tbody td:nth-child(2) { color: #565b70; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
            .observability-detail { color: #656a7b; font-size: 12px; margin-top: 6px; white-space: pre-wrap; }
            .observability-empty { color: #707486; padding: 28px 18px; text-align: center; }
            .observability-pagination { padding: 14px 24px 4px; }
            .observability-page .dataTables_wrapper { padding: 0 24px 18px; }
            .observability-page .observability-table-toolbar { align-items: center; display: flex; justify-content: flex-end; min-height: 66px; }
            .observability-page .dataTables_wrapper .dataTables_filter { color: #656a7b; float: none; font-size: 13px; margin: 0; }
            .observability-page .dataTables_wrapper .dataTables_filter label { align-items: center; display: flex; gap: 10px; margin: 0; }
            .observability-page .dataTables_wrapper .dataTables_filter input { background: #fff; border: 1px solid var(--form-link-border); border-radius: 6px; height: 38px; margin: 0; min-width: 240px; padding: 7px 10px; }
            .observability-page .dataTables_wrapper .dataTables_filter input:focus { border-color: var(--form-link-primary); box-shadow: 0 0 0 3px rgba(108, 93, 211, .12); outline: 0; }
            .observability-page .dataTables_wrapper .dataTables_processing { background: #fff; border: 1px solid var(--form-link-border); border-radius: 8px; box-shadow: 0 4px 16px rgba(20, 20, 43, .08); color: #55596a; padding: 14px 20px; }
            .observability-page .observability-table-footer { align-items: center; border-top: 1px solid var(--form-link-border); color: #73788a; display: flex; flex-wrap: wrap; justify-content: space-between; margin-top: 8px; padding-top: 14px; }
            .observability-page .dataTables_wrapper .dataTables_info { color: #73788a; float: none; padding: 0; }
            .observability-page .dataTables_wrapper .dataTables_paginate { float: none; padding: 0; }
            .observability-page .dataTables_wrapper .dataTables_paginate .paginate_button { border-radius: 6px; margin-left: 3px; padding: 6px 10px; }
            .observability-page .dataTables_wrapper .dataTables_paginate .paginate_button.current { background: var(--form-link-primary-soft) !important; border: 1px solid transparent !important; color: var(--form-link-primary) !important; font-weight: 700; }
            .observability-page .dataTables_wrapper .dataTables_paginate .paginate_button:hover { background: #f4f5fb !important; border: 1px solid var(--form-link-border) !important; color: #333 !important; }
            .observability-note { color: #73788a; font-size: 12px; margin: 0; padding: 0 24px 16px; }
            @media (max-width: 767.98px) {
                .observability-card-header { padding-left: 16px; padding-right: 16px; }
                .observability-table-wrap { padding: 0 16px; }
                .observability-page .dataTables_wrapper { padding-left: 16px; padding-right: 16px; }
                .observability-filter { grid-template-columns: repeat(2, minmax(0, 1fr)); }
                .observability-filter__actions { justify-content: flex-end; }
                .observability-page .observability-table-toolbar { justify-content: stretch; }
                .observability-page .dataTables_wrapper .dataTables_filter, .observability-page .dataTables_wrapper .dataTables_filter label { width: 100%; }
                .observability-page .dataTables_wrapper .dataTables_filter input { flex: 1; min-width: 0; }
                .observability-page .observability-table-footer { align-items: flex-start; flex-direction: column; gap: 12px; }
            }
            @media (max-width: 420px) {
                .observability-filter { grid-template-columns: 1fr; }
                .observability-filter__actions { align-items: stretch; flex-direction: column; }
                .observability-filter__actions .btn { min-height: 44px; width: 100%; }
            }
        </style>
    @endpush

    @php
        $tabLabels = __('observability.tabs');
        $sourceFilters = [
            'requests' => ['request_id', 'status', 'actor'],
            'audit' => ['request_id', 'action', 'actor'],
            'operations' => ['request_id', 'operation', 'status', 'actor'],
            'security' => ['request_id', 'type'],
            'activity' => ['action', 'actor'],
        ][$activeSource];
        $display = function ($value) {
            if ($value === null || $value === '') return __('observability.none');
            if (is_array($value) || is_object($value)) return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return (string) $value;
        };
        $actorLabel = function ($record) {
            if (!empty($record->actor_name)) return $record->actor_name;
            if (($record->actor_type ?? null) === 'user') return __('observability.none');
            if (!empty($record->actor_type)) return $record->actor_type.': '.($record->user_id ?? __('observability.none'));
            return __('observability.none');
        };
        $safeJson = function ($value) use ($display) {
            return is_string($value) ? $value : $display($value);
        };
    @endphp

    <main class="container-fluid form-links-page observability-page">
        <header class="page-heading">
            <h2>{{ __('observability.title') }}</h2>
            <p>{{ __('observability.intro') }}</p>
        </header>

        <section class="card observability-panel" aria-label="{{ __('observability.tabs.'.$activeSource) }}">
            <div class="card-header observability-card-header">
                <nav class="observability-tabs" aria-label="{{ __('observability.title') }}">
                    @foreach ($tabLabels as $source => $label)
                        <a href="{{ route('admin.observability.index', array_merge($filters, ['source' => $source])) }}"
                           @if ($activeSource === $source) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
            </div>

            <form id="observability-filter" method="GET" action="{{ route('admin.observability.index') }}" class="card-body observability-filter" aria-label="{{ __('observability.filter') }}">
                <input type="hidden" name="source" value="{{ $activeSource }}">
                <div><label for="obs-from">{{ __('observability.from') }}</label><input class="form-control" id="obs-from" name="from" type="date" value="{{ $filters['from'] ?? '' }}"></div>
                <div><label for="obs-to">{{ __('observability.to') }}</label><input class="form-control" id="obs-to" name="to" type="date" value="{{ $filters['to'] ?? '' }}"></div>
                @foreach ($sourceFilters as $filter)
                    <div>
                        <label for="obs-{{ $filter }}">{{ __('observability.'.$filter) }}</label>
                        <input class="form-control" id="obs-{{ $filter }}" name="{{ $filter }}" type="{{ $filter === 'actor' ? 'number' : 'search' }}" value="{{ $filters[$filter] ?? '' }}" @if ($filter === 'actor') min="1" @endif>
                    </div>
                @endforeach
                <div class="observability-filter__actions">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-filter" aria-hidden="true"></i>{{ __('observability.apply') }}</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.observability.index', ['source' => $activeSource]) }}"><i class="fas fa-undo" aria-hidden="true"></i>{{ __('observability.reset') }}</a>
                </div>
            </form>

            @if ($errors->any())
                <div class="alert alert-danger mx-3" role="alert">{{ $errors->first() }}</div>
            @endif

            @if (!$sourceAvailable)
                <div class="card-body observability-empty" role="status">{{ __('observability.unavailable') }}</div>
            @else
                <div class="observability-table-wrap">
                    <table id="observability-table" class="table table-hover observability-table" data-source="{{ $activeSource }}" data-ajax-url="{{ route('admin.observability.data') }}">
                        <thead><tr>
                            @if ($activeSource === 'requests')
                                <th>{{ __('observability.time') }}</th><th>{{ __('observability.request') }}</th><th>{{ __('observability.actor_label') }}</th><th>{{ __('observability.route') }}</th><th>{{ __('observability.status') }}</th><th>{{ __('observability.duration') }}</th><th>{{ __('observability.response_size') }}</th>
                            @elseif ($activeSource === 'audit')
                                <th>{{ __('observability.time') }}</th><th>{{ __('observability.request') }}</th><th>{{ __('observability.actor_label') }}</th><th>{{ __('observability.event') }}</th><th>{{ __('observability.action') }}</th><th>{{ __('observability.subject') }}</th><th>{{ __('observability.route') }}</th><th>{{ __('observability.changes') }}</th>
                            @elseif ($activeSource === 'operations')
                                <th>{{ __('observability.time') }}</th><th>{{ __('observability.request') }}</th><th>{{ __('observability.actor_label') }}</th><th>{{ __('observability.operation') }}</th><th>{{ __('observability.result') }}</th><th>{{ __('observability.duration') }}</th><th>{{ __('observability.details') }}</th>
                            @elseif ($activeSource === 'security')
                                <th>{{ __('observability.time') }}</th><th>{{ __('observability.type') }}</th><th>{{ __('observability.request') }}</th><th>{{ __('observability.route') }}</th><th>{{ __('observability.method') }}</th><th>{{ __('observability.ip_hash') }}</th><th>{{ __('observability.reason') }}</th><th>{{ __('observability.attempts') }}</th>
                            @else
                                <th>{{ __('observability.time') }}</th><th>{{ __('observability.source') }}</th><th>{{ __('observability.request') }}</th><th>{{ __('observability.actor_label') }}</th><th>{{ __('observability.action') }}</th><th>{{ __('observability.subject') }}</th><th>{{ __('observability.details') }}</th>
                            @endif
                        </tr></thead>
                        <tbody>
                        @foreach ($records as $record)
                            <tr>
                                @if ($activeSource === 'requests')
                                    <td>{{ $display($record->time ?? $record->created_at ?? null) }}</td><td>{{ $display($record->request_id ?? null) }}</td><td>{{ $actorLabel($record) }}</td><td>{{ $display($record->method ?? null) }} {{ $display($record->route_name ?? null) }}</td><td>{{ $display($record->status_code ?? null) }}</td><td>{{ $display($record->duration_ms ?? null) }} ms</td><td>{{ $display($record->response_size ?? null) }} B</td>
                                @elseif ($activeSource === 'audit')
                                    <td>{{ $display($record->created_at ?? null) }}</td><td>{{ $display($record->request_id ?? null) }}</td><td>{{ $actorLabel($record) }}</td><td>{{ $display($record->event ?? null) }}</td><td>{{ $display($record->action ?? null) }}</td><td>{{ $display(($record->model_type ?? null) ? (($record->model_type ?? '').' #'.($record->model_id ?? '')) : null) }}</td><td>{{ $display(($record->method ?? null) ? (($record->method ?? '').' '.($record->route ?? '')) : ($record->route ?? null)) }}</td><td>@forelse ($record->safe_changes as $change)<div><strong>{{ $change['field'] }}</strong>: {{ $display($change['old']) }} → {{ $display($change['new']) }}</div>@empty{{ __('observability.none') }}@endforelse</td>
                                @elseif ($activeSource === 'operations')
                                    <td>{{ $display($record->started_at ?? $record->created_at ?? null) }}</td><td>{{ $display($record->request_id ?? null) }}</td><td>{{ $actorLabel($record) }}</td><td>{{ $display($record->operation ?? null) }}</td><td>{{ $display($record->status ?? null) }}</td><td>{{ $display($record->duration_ms ?? null) }} ms</td><td><details><summary>{{ __('observability.details') }}</summary><div class="observability-detail">{{ $safeJson($record->stats ?? null) }}{{ $record->safe_data ? "\n".$record->safe_data : '' }}</div></details></td>
                                @elseif ($activeSource === 'security')
                                    @php($extra = $record->safe_extra ?? [])
                                    <td>{{ $display($record->time ?? $record->created_at ?? null) }}</td><td>{{ $display($record->type ?? null) }}</td><td>{{ $display($extra['request_id'] ?? null) }}</td><td>{{ $display($extra['route'] ?? null) }}</td><td>{{ $display($extra['method'] ?? null) }}</td><td>{{ $display($extra['ip_hash'] ?? null) }}</td><td>{{ $display($extra['reason'] ?? null) }}</td><td>{{ $display($extra['attempts'] ?? null) }}</td>
                                @else
                                    <td>{{ $display($record->created_at ?? null) }}</td><td>{{ $display($record->source ?? null) }}</td><td>{{ $display($record->request_id ?? null) }}</td><td>{{ $actorLabel($record) }}</td><td>{{ $display($record->safe_action ?? null) }}</td><td>{{ $display(($record->model_type ?? null) ? (($record->model_type ?? '').' #'.($record->model_id ?? '')) : null) }}</td><td><details><summary>{{ __('observability.details') }}</summary><div class="observability-detail">{{ $record->safe_data ?? __('observability.none') }}</div></details></td>
                                @endif
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <p class="observability-note">{{ __('observability.showing') }}</p>
        </section>
    </main>
@endsection

@push('scripts')
    @if ($sourceAvailable)
        <script src="{{ asset('vendor/datatables/js/jquery.dataTables.min.js') }}"></script>
        <script src="{{ asset('vendor/datatables/js/dataTables.bootstrap4.min.js') }}"></script>
        <script>
            $(function () {
                const table = $('#observability-table');
                if (!table.length) return;
                table.DataTable({
                    processing: true,
                    serverSide: true,
                    searching: true,
                    ordering: true,
                    lengthChange: false,
                    pageLength: 25,
                    dom: '<"observability-table-toolbar"f>t<"observability-table-footer"ip>',
                    scrollX: true,
                    autoWidth: false,
                    ajax: {
                        url: table.data('ajax-url'),
                        data: function (data) {
                            $('#observability-filter').serializeArray().forEach(function (field) { data[field.name] = field.value; });
                        }
                    },
                    columns: table.find('thead th').map(function (index) {
                        const source = table.data('source');
                        const orderable = {
                            requests: [0, 1, 2, 3, 4, 5, 6],
                            audit: [0, 1, 2, 3, 4, 5, 6],
                            operations: [0, 1, 2, 3, 4, 5],
                            security: [0, 1],
                            activity: [0, 1, 2, 3, 4, 5]
                        }[source];
                        return { data: index, orderable: orderable.includes(index), render: $.fn.dataTable.render.text() };
                    }).get(),
                    language: {
                        processing: @json(__('observability.processing')),
                        search: @json(__('observability.search')),
                        zeroRecords: @json(__('observability.empty')),
                        emptyTable: @json(__('observability.empty')),
                        info: @json(__('observability.table_info')),
                        infoEmpty: @json(__('observability.table_info_empty')),
                        infoFiltered: @json(__('observability.table_info_filtered')),
                        paginate: { previous: @json(__('observability.previous')), next: @json(__('observability.next')) }
                    }
                });
            });
        </script>
    @endif
@endpush
