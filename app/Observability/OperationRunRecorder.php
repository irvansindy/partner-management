<?php

namespace App\Observability;

use App\Audit\AuditContext;
use App\Models\OperationRun;
use App\Support\ObservabilityFailure;
use Throwable;

final class OperationRunRecorder
{
    public function __construct(private AuditContext $auditContext)
    {
    }

    public function start(string $operation): OperationRunContext
    {
        $startedAt = hrtime(true);
        $run = null;

        try {
            $context = $this->auditContext->values();
            $userId = $context['user_id'] ?? null;
            $run = OperationRun::create([
                'request_id' => $context['request_id'] ?? null,
                'user_id' => $userId,
                'actor_type' => $userId ? 'user' : (app()->runningInConsole() ? 'system' : ($context['actor_type'] ?? 'public')),
                'operation' => $operation,
                'status' => 'running',
                'started_at' => now(),
            ]);
        } catch (Throwable $exception) {
            ObservabilityFailure::report('Could not start operation run.', $exception, ['operation' => $operation]);
        }

        return new OperationRunContext($run, $startedAt);
    }

    public function complete(OperationRunContext $context, array $stats = []): void
    {
        $this->finish($context, 'completed', $stats);
    }

    public function fail(OperationRunContext $context, Throwable $error): void
    {
        $this->finish($context, 'failed', []);
    }

    private function finish(OperationRunContext $context, string $status, array $stats): void
    {
        if (!$context->run) {
            return;
        }

        try {
            $context->run->forceFill([
                'status' => $status,
                'stats' => $this->safeStats($stats),
                'finished_at' => now(),
                'duration_ms' => (int) min(PHP_INT_MAX, max(0, intdiv(hrtime(true) - $context->startedAtNanoseconds, 1_000_000))),
            ])->save();
        } catch (Throwable $exception) {
            ObservabilityFailure::report('Could not finish operation run.', $exception, [
                'operation_run_id' => $context->run->getKey(),
                'status' => $status,
            ]);
        }
    }

    private function safeStats(array $stats): array
    {
        $safe = [];
        foreach ($stats as $key => $value) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key)) {
                continue;
            }
            if (is_bool($value) || (is_int($value) && $value >= 0)) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }
}
