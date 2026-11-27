<?php

namespace App\Http\Controllers\Admin;

use App\Audit\AuditRedactor;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ObservabilityController
{
    private const SOURCES = ['requests', 'audit', 'operations', 'security', 'activity'];

    public function index(Request $request): View
    {
        $source = in_array($request->query('source'), self::SOURCES, true)
            ? $request->query('source')
            : 'requests';

        $filters = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date'],
            'to' => ['nullable', 'required_with:from', 'date', 'after_or_equal:from'],
            'request_id' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:32'],
            'type' => ['nullable', 'string', 'max:64'],
            'actor' => ['nullable', 'integer', 'min:1'],
            'action' => ['nullable', 'string', 'max:100'],
            'operation' => ['nullable', 'string', 'max:100'],
        ]);

        if (empty($filters['from']) && empty($filters['to'])) {
            $filters['from'] = Carbon::today()->subDays(30)->toDateString();
            $filters['to'] = Carbon::today()->toDateString();
        }

        if (!empty($filters['from']) && !empty($filters['to'])
            && Carbon::parse($filters['from'])->diffInDays(Carbon::parse($filters['to'])) > 30) {
            throw ValidationException::withMessages(['to' => __('observability.date_range_limit')]);
        }

        $query = $this->queryFor($source, $filters);
        $available = $query !== null;
        $records = $available ? $query->simplePaginate(25)->appends(array_merge($filters, ['source' => $source])) : null;

        if ($records && $source === 'audit') {
            $this->attachAuditChanges($records->items());
        }
        if ($records && in_array($source, ['operations', 'activity'], true)) {
            foreach ($records->items() as $record) {
                $record->safe_data = $this->redactedJson($record->safe_data ?? null);
                if ($source === 'operations') $record->stats = $this->redactedJson($record->stats ?? null);
                if ($source === 'activity') $record->safe_action = $this->redactedJson($record->safe_action ?? null) ?? ($record->safe_action ?? null);
            }
        }
        if ($records && $source === 'security') {
            foreach ($records->items() as $record) {
                $record->safe_extra = $this->securityExtra($record->safe_extra ?? null);
            }
        }
        if ($records) $this->attachActorNames($records->items());

        return view('admin.observability.index', [
            'activeSource' => $source,
            'filters' => $filters,
            'records' => $records,
            'sourceAvailable' => $available,
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $source = in_array($request->query('source'), self::SOURCES, true) ? $request->query('source') : 'requests';
        $filters = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date'], 'to' => ['nullable', 'required_with:from', 'date', 'after_or_equal:from'],
            'request_id' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'string', 'max:32'],
            'type' => ['nullable', 'string', 'max:64'], 'actor' => ['nullable', 'integer', 'min:1'],
            'action' => ['nullable', 'string', 'max:100'], 'operation' => ['nullable', 'string', 'max:100'],
            'draw' => ['nullable', 'integer', 'min:0'], 'start' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'length' => ['nullable', 'integer', 'min:1', 'max:100'], 'search.value' => ['nullable', 'string', 'max:100'],
            'order' => ['nullable', 'array', 'max:1'], 'order.0.column' => ['nullable', 'integer', 'min:0', 'max:20'],
            'order.0.dir' => ['nullable', 'in:asc,desc'],
        ]);
        if (empty($filters['from']) && empty($filters['to'])) {
            $filters['from'] = Carbon::today()->subDays(30)->toDateString();
            $filters['to'] = Carbon::today()->toDateString();
        }
        if (!empty($filters['from']) && !empty($filters['to']) && Carbon::parse($filters['from'])->diffInDays(Carbon::parse($filters['to'])) > 30) {
            throw ValidationException::withMessages(['to' => __('observability.date_range_limit')]);
        }

        $draw = (int) ($filters['draw'] ?? 0);
        $start = (int) ($filters['start'] ?? 0);
        $length = min(100, (int) ($filters['length'] ?? 25));
        $search = trim((string) data_get($filters, 'search.value', ''));
        $baseFilters = array_intersect_key($filters, array_flip(['from', 'to']));
        $totalQuery = $this->queryFor($source, $baseFilters);
        $filteredQuery = $this->queryFor($source, $filters);
        if (!$totalQuery || !$filteredQuery) {
            return response()->json(['draw' => $draw, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => []]);
        }
        $recordsTotal = (clone $totalQuery)->reorder()->count();
        if ($search !== '') $this->applyGlobalSearch($filteredQuery, $source, $search);
        $recordsFiltered = (clone $filteredQuery)->reorder()->count();
        $this->applyOrdering($filteredQuery, $source, $request->input('order.0.column'), $request->input('order.0.dir'));
        $records = $filteredQuery->offset($start)->limit($length)->get();
        $this->prepareRecords($records, $source);
        $this->attachActorNames($records->all());

        return response()->json([
            'draw' => $draw, 'recordsTotal' => $recordsTotal, 'recordsFiltered' => $recordsFiltered,
            'data' => $records->map(fn ($record) => $this->rowData($record, $source))->values(),
        ]);
    }

    private function applyOrdering(Builder $query, string $source, $column, ?string $direction): void
    {
        $orderable = [
            'requests' => [0 => 'time', 1 => 'request_id', 2 => 'user_id', 3 => 'route_name', 4 => 'status_code', 5 => 'duration_ms', 6 => 'response_size'],
            'audit' => [0 => 'created_at', 1 => 'request_id', 2 => 'user_id', 3 => 'event', 4 => 'action', 5 => 'model_type', 6 => 'route'],
            'operations' => [0 => 'started_at', 1 => 'request_id', 2 => 'user_id', 3 => 'operation', 4 => 'status', 5 => 'duration_ms'],
            'security' => [0 => 'time', 1 => 'type'],
            'activity' => [0 => 'created_at', 1 => 'source', 2 => 'request_id', 3 => 'user_id', 4 => 'safe_action', 5 => 'model_type'],
        ][$source];

        $column = (int) $column;
        $direction = $direction === 'asc' ? 'asc' : 'desc';
        $table = ['requests' => 'request_logs', 'audit' => 'audit_events', 'operations' => 'operation_runs', 'security' => 'blocked_requests'][$source] ?? null;
        if (isset($orderable[$column]) && (!$table || Schema::hasColumn($table, $orderable[$column]))) {
            $query->reorder()->orderBy($orderable[$column], $direction);
        } else {
            $dateColumn = $source === 'operations' ? 'started_at' : (in_array($source, ['security', 'requests'], true) ? 'time' : 'created_at');
            if ($table && !Schema::hasColumn($table, $dateColumn)) $dateColumn = Schema::hasColumn($table, 'created_at') ? 'created_at' : 'id';
            $query->reorder()->orderByDesc($dateColumn);
        }
        $query->orderByDesc('id');
    }

    private function applyGlobalSearch(Builder $query, string $source, string $search): void
    {
        $columns = [
            'requests' => ['request_id', 'actor_type', 'method', 'route_name', 'status_code'],
            'audit' => ['request_id', 'actor_type', 'event', 'action', 'model_type', 'route', 'method'],
            'operations' => ['request_id', 'actor_type', 'operation', 'status'],
            'security' => ['type'],
            'activity' => ['request_id', 'actor_type', 'safe_action', 'model_type', 'source'],
        ][$source];
        $query->where(function (Builder $where) use ($columns, $search) {
            foreach ($columns as $column) $where->orWhere($column, 'like', '%'.$search.'%');
        });
    }

    private function prepareRecords($records, string $source): void
    {
        if ($source === 'audit') $this->attachAuditChanges($records->all());
        foreach ($records as $record) {
            if (in_array($source, ['operations', 'activity'], true)) {
                $record->safe_data = $this->redactedJson($record->safe_data ?? null);
                if ($source === 'operations') $record->stats = $this->redactedJson($record->stats ?? null);
                if ($source === 'activity') $record->safe_action = $this->redactedJson($record->safe_action ?? null) ?? ($record->safe_action ?? null);
            }
            if ($source === 'security') $record->safe_extra = $this->securityExtra($record->safe_extra ?? null);
        }
    }

    private function attachActorNames(array $records): void
    {
        if (!$records || !Schema::hasTable('users')) return;
        $ids = collect($records)->pluck('user_id')->filter()->unique()->values();
        if ($ids->isEmpty()) return;
        $names = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');
        foreach ($records as $record) {
            $record->actor_name = isset($record->user_id) ? ($names[$record->user_id] ?? null) : null;
        }
    }

    private function rowData(object $record, string $source): array
    {
        $none = __('observability.none');
        $actor = $record->actor_name ?? (($record->actor_type ?? null) ? $record->actor_type.': '.($record->user_id ?? $none) : $none);
        $value = fn ($v) => is_array($v) || is_object($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ($v === null || $v === '' ? $none : (string) $v);
        $subject = ($record->model_type ?? null) ? $record->model_type.' #'.($record->model_id ?? '') : $none;
        return match ($source) {
            'requests' => [$value($record->time ?? $record->created_at ?? null), $value($record->request_id ?? null), $value($actor), trim(($record->method ?? '').' '.($record->route_name ?? '')), $value($record->status_code ?? null), $value($record->duration_ms ?? null).' ms', $value($record->response_size ?? null).' B'],
            'audit' => [$value($record->created_at ?? null), $value($record->request_id ?? null), $value($actor), $value($record->event ?? null), $value($record->action ?? null), $subject, trim(($record->method ?? '').' '.($record->route ?? '')), collect($record->safe_changes ?? [])->map(fn ($c) => $c['field'].': '.$value($c['old']).' → '.$value($c['new']))->implode("\n") ?: $none],
            'operations' => [$value($record->started_at ?? $record->created_at ?? null), $value($record->request_id ?? null), $value($actor), $value($record->operation ?? null), $value($record->status ?? null), $value($record->duration_ms ?? null).' ms', trim(collect([$record->stats ?? null, $record->safe_data ?? null])->filter()->implode("\n")) ?: $none],
            'security' => [$value($record->time ?? $record->created_at ?? null), $value($record->type ?? null), $value($record->safe_extra['request_id'] ?? null), $value($record->safe_extra['route'] ?? null), $value($record->safe_extra['method'] ?? null), $value($record->safe_extra['ip_hash'] ?? null), $value($record->safe_extra['reason'] ?? null), $value($record->safe_extra['attempts'] ?? null)],
            default => [$value($record->created_at ?? null), $value($record->source ?? null), $value($record->request_id ?? null), $value($actor), $value($record->safe_action ?? null), $subject, trim(($record->safe_data ?? '')) ?: $none],
        };
    }

    private function queryFor(string $source, array $filters): ?Builder
    {
        $table = [
            'requests' => 'request_logs',
            'audit' => 'audit_events',
            'operations' => 'operation_runs',
            'security' => 'blocked_requests',
        ][$source] ?? null;

        if ($source === 'activity') {
            return $this->activityQuery($filters);
        }
        if (!$table || !Schema::hasTable($table)) {
            return null;
        }

        $columns = [
            'requests' => ['id', 'request_id', 'user_id', 'actor_type', 'method', 'route_name', 'status_code', 'duration_ms', 'response_size', 'time', 'created_at'],
            'audit' => ['id', 'request_id', 'user_id', 'actor_type', 'event', 'action', 'model_type', 'model_id', 'route', 'method', 'created_at'],
            'operations' => ['id', 'request_id', 'user_id', 'actor_type', 'operation', 'status', 'stats', 'metadata', 'started_at', 'finished_at', 'duration_ms', 'created_at'],
            'security' => ['id', 'type', 'extra', 'time', 'created_at'],
        ][$source];
        $columns = array_values(array_filter($columns, fn ($column) => Schema::hasColumn($table, $column)));
        $aliases = $source === 'security' ? ['extra' => 'safe_extra'] : ['metadata' => 'safe_data'];
        $query = DB::table($table)->select(array_values(array_diff($columns, array_keys($aliases))));
        if ($source === 'requests' && Schema::hasColumn($table, 'route_name')) {
            $query->where('route_name', '!=', 'admin.observability.data');
        }
        foreach ($aliases as $column => $alias) {
            if (in_array($column, $columns, true)) $query->addSelect(DB::raw($column . ' as ' . $alias));
        }

        $dateColumn = $source === 'operations' ? 'started_at' : ($source === 'security' ? 'time' : ($source === 'requests' ? 'time' : 'created_at'));
        $this->applyDateFilters($query, $table, $dateColumn, $filters);
        if (!empty($filters['request_id']) && Schema::hasColumn($table, 'request_id')) $query->where('request_id', 'like', '%' . $filters['request_id'] . '%');
        if ($source === 'security' && !empty($filters['request_id']) && Schema::hasColumn($table, 'extra')) {
            $driver = DB::connection()->getDriverName();
            $expression = $driver === 'pgsql'
                ? "extra->>'request_id'"
                : ($driver === 'mysql' ? "JSON_UNQUOTE(JSON_EXTRACT(extra, '$.request_id'))" : "json_extract(extra, '$.request_id')");
            $query->whereRaw($expression . ' LIKE ?', ['%' . $filters['request_id'] . '%']);
        }
        if (!empty($filters['actor']) && Schema::hasColumn($table, 'user_id')) $query->where('user_id', $filters['actor']);

        if ($source === 'requests' && !empty($filters['status']) && Schema::hasColumn($table, 'status_code')) $query->where('status_code', $filters['status']);
        if ($source === 'security' && !empty($filters['type']) && Schema::hasColumn($table, 'type')) $query->where('type', $filters['type']);
        if ($source === 'audit' && !empty($filters['action']) && Schema::hasColumn($table, 'action')) $query->where('action', 'like', '%' . $filters['action'] . '%');
        if ($source === 'operations') {
            if (!empty($filters['operation']) && Schema::hasColumn($table, 'operation')) $query->where('operation', 'like', '%' . $filters['operation'] . '%');
            if (!empty($filters['status']) && Schema::hasColumn($table, 'status')) $query->where('status', $filters['status']);
        }

        return $query->orderByDesc(Schema::hasColumn($table, $dateColumn) ? $dateColumn : 'id')->orderByDesc('id');
    }

    private function activityQuery(array $filters): ?Builder
    {
        $parts = [];
        foreach ([['master_activity_logs', 'master'], ['activity_logs', 'legacy']] as [$table, $kind]) {
            if (!Schema::hasTable($table)) continue;
            $query = DB::table($table)->selectRaw('? as source, id', [$kind]);
            foreach (['request_id', 'user_id', 'actor_type', 'action', 'model_type', 'model_id', 'data', 'created_at'] as $column) {
                if ($column === 'action' && $kind === 'master') {
                    $query->addSelect(DB::raw('action as safe_action'));
                } elseif ($column === 'data') {
                    $query->addSelect($kind === 'legacy' && Schema::hasColumn($table, 'data') ? DB::raw('data as safe_data') : DB::raw('NULL as safe_data'));
                } elseif (Schema::hasColumn($table, $column)) {
                    $query->addSelect($column === 'action' ? DB::raw('action as safe_action') : $column);
                } else {
                    $query->addSelect(DB::raw('NULL as ' . $column));
                }
            }
            if ($kind === 'legacy' && Schema::hasColumn($table, 'description')) {
                // The free-text description is intentionally never selected.
            }
            $this->applyDateFilters($query, $table, 'created_at', $filters);
            if (!empty($filters['actor']) && Schema::hasColumn($table, 'user_id')) $query->where('user_id', $filters['actor']);
            if (!empty($filters['action']) && Schema::hasColumn($table, 'action')) $query->where('action', 'like', '%' . $filters['action'] . '%');
            $parts[] = $query;
        }

        if (!$parts) return null;
        $query = array_shift($parts);
        foreach ($parts as $part) $query->unionAll($part);

        return DB::query()->fromSub($query, 'activity_records')->orderByDesc('created_at')->orderByDesc('id');
    }

    private function applyDateFilters(Builder $query, string $table, string $column, array $filters): void
    {
        if (!Schema::hasColumn($table, $column)) {
            $column = Schema::hasColumn($table, 'created_at') ? 'created_at' : '';
        }
        if (!$column) return;
        if (!empty($filters['from'])) $query->whereDate($column, '>=', $filters['from']);
        if (!empty($filters['to'])) $query->whereDate($column, '<=', $filters['to']);
    }

    private function attachAuditChanges(array $events): void
    {
        $ids = array_map(fn ($event) => $event->id, $events);
        if (!$ids || !Schema::hasTable('audit_event_changes')) {
            foreach ($events as $event) $event->safe_changes = [];
            return;
        }
        $redactor = app(AuditRedactor::class);
        $changes = DB::table('audit_event_changes')->whereIn('audit_event_id', $ids)
            ->select(['audit_event_id', 'field', 'old_value', 'new_value', 'sensitive'])->get()->groupBy('audit_event_id');

        foreach ($events as $event) {
            $event->safe_changes = ($changes[$event->id] ?? collect())->map(function ($change) use ($redactor) {
                $field = (string) $change->field;
                $old = $this->decodeJson($change->old_value);
                $new = $this->decodeJson($change->new_value);
                if ($change->sensitive || $redactor->isSensitive($field)) {
                    $old = $new = '[REDACTED]';
                } else {
                    $old = $redactor->redact([$field => $old])[$field] ?? null;
                    $new = $redactor->redact([$field => $new])[$field] ?? null;
                }
                return ['field' => $field, 'old' => $old, 'new' => $new];
            })->all();
        }
    }

    private function redactedJson($value): ?string
    {
        if ($value === null || $value === '') return null;
        $decoded = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($decoded)) return null;
        return json_encode(app(AuditRedactor::class)->redact($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function securityExtra($value): array
    {
        $extra = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($extra)) return [];
        $safe = [];
        foreach (['request_id', 'route', 'method', 'reason'] as $key) {
            if (!isset($extra[$key]) || !is_string($extra[$key])) continue;
            if ($key === 'reason') {
                $reasons = [
                    'Invalid request headers' => 'invalid_headers',
                    'Request rate limit exceeded' => 'rate_limit',
                    'User-Agent blocked by policy' => 'blocked_user_agent',
                    'Unsupported Content-Type' => 'unsupported_content_type',
                    'Security event' => 'security_event',
                ];
                $safe[$key] = isset($reasons[$extra[$key]]) ? __('observability.reasons.' . $reasons[$extra[$key]]) : __('observability.reasons.security_event');
                continue;
            }
            $safe[$key] = mb_substr($extra[$key], 0, 200);
        }
        if (isset($extra['ip_hash']) && is_string($extra['ip_hash']) && preg_match('/^[a-f0-9]{64}$/i', $extra['ip_hash'])) {
            $safe['ip_hash'] = $extra['ip_hash'];
        }
        if (isset($extra['attempts']) && is_int($extra['attempts'])) $safe['attempts'] = max(0, $extra['attempts']);
        return $safe;
    }

    private function decodeJson($value)
    {
        if ($value === null) return null;
        $decoded = json_decode((string) $value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : (string) $value;
    }
}
