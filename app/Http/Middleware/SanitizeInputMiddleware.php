<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Log;
use App\Helpers\SanitizeHelper;
use App\Helpers\SecurityLogHelper;
use Illuminate\Support\Str;
use App\Models\BlockedRequest;
use App\Models\Notifications;
use App\Events\SecurityAlertEvent;
use App\Support\ObservabilityFailure;
use Throwable;

class SanitizeInputMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->attributes->get('request_id')) {
            $request->attributes->set('request_id', (string) Str::uuid());
        }

        $ip = $request->ip();
        $ua = $request->userAgent();

        // 🛡️ Header Injection Protection
        if ($this->hasSuspiciousHeaders($request)) {
            $this->logThreat('HEADER_INJECTION', [
                'reason'  => 'Terdeteksi karakter berbahaya pada header',
                'headers' => $request->headers->all()
            ]);
            abort(400, 'Bad Request: Header tidak valid');
        }

        // 🚨 Rate limit per IP
        $rateKey = 'global:' . $ip;
        if (RateLimiter::tooManyAttempts($rateKey, 100)) {
            $this->logThreat('RATE_LIMIT', [
                'reason'   => 'Terlalu banyak request dalam 60 detik',
                'attempts' => RateLimiter::attempts($rateKey)
            ]);
            abort(429, __('rate_limit.message'), [
                'Retry-After' => max(1, RateLimiter::availableIn($rateKey)),
            ]);
        }
        RateLimiter::hit($rateKey, 60);

        // 🚫 Block suspicious User-Agent
        $blockedAgents = ['curl', 'wget', 'python', 'nikto', 'sqlmap', 'fuzzer', 'scanner'];
        if (preg_match('/(' . implode('|', $blockedAgents) . ')/i', $ua)) {
            $this->logThreat('BLOCKED_UA', [
                'reason' => 'User-Agent terlarang: ' . $ua
            ]);
            abort(403, 'Forbidden: User-Agent tidak diizinkan.');
        }

        // 🚫 Block unsupported Content-Type
        if ($request->isMethod('post') || $request->isMethod('put') || $request->isMethod('patch')) {
            $allowedContentTypes = [
                'application/json',
                'application/x-www-form-urlencoded',
                'multipart/form-data'
            ];
            $contentType = $request->header('Content-Type');
            if ($contentType && !Str::contains($contentType, $allowedContentTypes)) {
                $this->logThreat('BLOCKED_CONTENT_TYPE', [
                    'reason'        => 'Content-Type tidak didukung',
                    'content_type'  => $contentType
                ]);
                abort(415, 'Unsupported Media Type');
            }
        }

        // 🧼 Sanitize ALL inputs (query, body, headers)
        $sanitizedData = SanitizeHelper::sanitizeArray(
            $request->all(),                // Semua data (query + body)
            htmlFields: ['content', 'description'], // HTML whitelist
            excludeFields: ['current_password', 'password', 'password_confirmation', 'token'],   // Exclude sensitive fields
            autoDetect: true
        );
        $request->merge($sanitizedData);

        // 🚀 Next middleware/controller
        $response = $next($request);

        // 🛡️ Security headers
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-XSS-Protection', '1; mode=block');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set(
            'Content-Security-Policy',
            "default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'; img-src 'self' data: blob: https:; font-src 'self' data: https:; style-src 'self' 'unsafe-inline' https:; script-src 'self' 'unsafe-inline' https:; connect-src 'self' https:"
        );
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');

        return $response;
    }
    /**
     * Persist security metadata and dispatch the local integration event.
     */
    private function logThreat(string $type, array $extra = []): void
    {
        try {
            $logData = SecurityLogHelper::createLogData($type, $extra);
        } catch (Throwable $error) {
            $logData = [
                'type' => $type,
                'ip' => '0.0.0.0',
                'user_agent' => [],
                'url' => url('/'),
                'extra' => [
                    'request_id' => request()->attributes->get('request_id'),
                    'route' => null,
                    'method' => request()->method(),
                    'ip_hash' => null,
                    'reason' => 'Security event',
                ],
                'time' => now()->toDateTimeString(),
            ];
            $this->reportSecuritySinkFailure('context', $error);
        }

        $this->safeSecuritySink('database', fn () => BlockedRequest::create($logData));
        $this->safeSecuritySink('file', fn () => Log::channel('security')->warning(
            $type, array_merge(['type' => $type], $logData['extra'])
        ));
        $requestId = $logData['extra']['request_id'] ?? null;
        $this->safeSecuritySink('notification', fn () => Notifications::create([
            'type' => $type,
            'message' => "[{$type}] " . $logData['extra']['reason']
                . ($requestId ? " [request_id: {$requestId}]" : ''),
            'is_read' => 0,
            'icon' => 'fas fa-shield-alt text-danger',
            'url' => $logData['url'],
        ]));
        $this->safeSecuritySink('event', fn () => event(new SecurityAlertEvent($logData)));
    }

    private function safeSecuritySink(string $sink, callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $error) {
            $this->reportSecuritySinkFailure($sink, $error);
        }
    }

    private function reportSecuritySinkFailure(string $sink, Throwable $error): void
    {
        ObservabilityFailure::report('Security observability sink failed', $error, [
            'sink' => $sink,
        ]);
    }

    /**
     * Cek apakah ada header mencurigakan
     */
    private function hasSuspiciousHeaders(Request $request): bool
    {
        foreach ($request->headers->all() as $key => $values) {
            foreach ($values as $value) {
                if (preg_match('/[\r\n\t]/', $value)) {
                    return true;
                }
            }
        }
        return false;
    }

}
