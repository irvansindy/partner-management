<?php

namespace App\Helpers;

use App\Support\SecurityLogSanitizer;

class SecurityLogHelper
{
    public static function createLogData(string $type, array $extra = []): array
    {
        return [
            'type' => $type,
            // The legacy column is NOT NULL; correlation uses extra.ip_hash instead.
            'ip' => '0.0.0.0',
            'user_agent' => [],
            'url' => url('/'),
            'extra' => app(SecurityLogSanitizer::class)->securityContext(request(), $type, $extra),
            'time' => now()->toDateTimeString(),
        ];
    }
}
