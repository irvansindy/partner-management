<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

class SecurityLogSanitizer
{
    public function securityContext(Request $request, string $type, array $extra = []): array
    {
        $reasons = [
            'HEADER_INJECTION' => 'Invalid request headers',
            'RATE_LIMIT' => 'Request rate limit exceeded',
            'BLOCKED_UA' => 'User-Agent blocked by policy',
            'BLOCKED_CONTENT_TYPE' => 'Unsupported Content-Type',
        ];
        $route = $request->route();
        $context = [
            'request_id' => $request->attributes->get('request_id'),
            'route' => $route ? $route->getName() : null,
            'method' => $request->method(),
            'ip_hash' => $this->hashIp($request->ip()),
            'reason' => $reasons[$type] ?? 'Security event',
        ];
        if ($type === 'RATE_LIMIT' && isset($extra['attempts']) && is_int($extra['attempts'])) {
            $context['attempts'] = max(0, $extra['attempts']);
        }

        return $context;
    }

    public function requestMetadata(Request $request): array
    {
        return [
            'method' => $request->method(),
            'route' => optional($request->route())->getName(),
            'status' => $request->attributes->get('response_status'),
            'request_id' => $request->attributes->get('request_id'),
            'user_id' => Auth::id(),
            'actor_type' => Auth::check() ? 'user' : 'public',
            'duration_ms' => $request->attributes->get('duration_ms'),
            'response_size' => $request->attributes->get('response_size'),
            'response_size_source' => $request->attributes->get('response_size_source'),
            'ip_hash' => $this->hashIp($request->ip()),
            'user_agent' => null,
        ];
    }

    public function exceptionContext(Throwable $error, Request $request): array
    {
        return array_merge($this->requestMetadata($request), [
            'exception' => get_class($error),
        ]);
    }

    private function hashIp(?string $ip): ?string
    {
        if (!$ip) {
            return null;
        }

        return hash_hmac('sha256', $ip, (string) config('app.key'));
    }
}
