<?php

namespace App\Helpers;

use App\Audit\AuditRedactor;
use App\Models\ActivityLogs;
use App\Models\MasterActivityLog;
use App\Support\ObservabilityFailure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

class UserActivityLogger
{
    protected static ?MasterActivityLog $currentMaster = null;
    protected static ?Request $currentRequest = null;

    protected static function master(): MasterActivityLog
    {
        // Re-read persisted state: an outer rollback may have removed the cached master or actions.
        $master = static::$currentMaster ? MasterActivityLog::find(static::$currentMaster->getKey()) : null;
        static::$currentMaster = $master ?? MasterActivityLog::create([
            'user_id' => Auth::id() ?: 0,
            'request_id' => request()->attributes->get('request_id'),
            'actor_type' => Auth::check() ? 'user' : 'system',
            'action' => [],
        ]);

        return static::$currentMaster;
    }

    public static function reset(): void
    {
        static::$currentMaster = null;
        static::$currentRequest = null;
    }

    public static function log(
        string $action,
        ?string $description = null,
        $model = null,
        ?array $data = null
    ): void {
        try {
            $request = request();
            if (static::$currentRequest !== $request) {
                static::reset();
                static::$currentRequest = $request;
            }

            DB::transaction(function () use ($action, $description, $model, $data) {
                $master = static::master();
                ActivityLogs::create([
                    'master_activity_log_id' => $master->id,
                    'user_id' => Auth::id(),
                    'action' => $action,
                    'description' => $description,
                    'model_type' => $model ? get_class($model) : null,
                    'model_id' => $model?->id,
                    'data' => $data === null ? null : app(AuditRedactor::class)->redact($data),
                    'ip_address' => null,
                ]);
                $actions = $master->action ?? [];
                $actions[] = [
                    'type' => $action,
                    'model' => $model ? class_basename($model) : null,
                    'description' => $description,
                    'timestamp' => now()->toDateTimeString(),
                ];
                $master->update(['action' => $actions]);
            });
        } catch (Throwable $error) {
            static::reset();
            ObservabilityFailure::report('Legacy activity persistence failed', $error);
        }
    }
}
