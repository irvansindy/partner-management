<?php

namespace App\Http\Middleware;

use Closure;
use App\Helpers\UserActivityLogger;
use App\Support\ObservabilityFailure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RequestIdMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('observability_started_at_ns', hrtime(true));
        foreach (['observability_recorded', 'response_status', 'duration_ms', 'response_size', 'response_size_source'] as $attribute) {
            $request->attributes->remove($attribute);
        }
        $incoming = (string) $request->header('X-Request-ID');
        $requestId = Str::isUuid($incoming) ? $incoming : (string) Str::uuid();

        $request->attributes->set('request_id', $requestId);
        UserActivityLogger::reset();
        try {
            Log::withContext(['request_id' => $requestId]);
        } catch (Throwable $error) {
            ObservabilityFailure::report('Request logging context failed', $error);
        }

        try {
            $response = $next($request);
        } finally {
            UserActivityLogger::reset();
            try {
                Log::withContext(['request_id' => null]);
            } catch (Throwable $error) {
                ObservabilityFailure::report('Request logging context cleanup failed', $error);
            }
        }
        $response->headers->set('X-Request-ID', $requestId);

        return $response;
    }
}
