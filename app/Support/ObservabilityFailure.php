<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

final class ObservabilityFailure
{
    public static function report(string $message, Throwable $error, array $context = []): void
    {
        try {
            $request = app()->bound('request') ? request() : null;
            Log::warning($message, array_merge([
                'request_id' => $request?->attributes->get('request_id'),
            ], $context, ['exception' => get_class($error)]));
        } catch (Throwable $ignored) {
            // A failed fallback must not recursively log or replace the business result.
        }
    }
}
