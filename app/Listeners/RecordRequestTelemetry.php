<?php

namespace App\Listeners;

use App\Models\RequestLog;
use App\Support\ObservabilityFailure;
use App\Support\SecurityLogSanitizer;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class RecordRequestTelemetry
{
    public function handle(RequestHandled $event): void
    {
        $request = $event->request;
        if ($request->attributes->get('observability_recorded')) {
            return;
        }
        $request->attributes->set('observability_recorded', true);

        try {
            $response = $event->response;
            $requestId = $request->attributes->get('request_id') ?: (string) Str::uuid();
            $request->attributes->set('request_id', $requestId);
            $response->headers->set('X-Request-ID', $requestId);
            $startedAt = $request->attributes->get('observability_started_at_ns');
            $request->attributes->set('response_status', $response->getStatusCode());
            $request->attributes->set('duration_ms', is_int($startedAt)
                ? max(0, (int) ceil((hrtime(true) - $startedAt) / 1_000_000)) : null);
            [$size, $source] = $this->bodySize($request, $response);
            $request->attributes->set('response_size', $size);
            $request->attributes->set('response_size_source', $source);
            $metadata = app(SecurityLogSanitizer::class)->requestMetadata($request);

            RequestLog::create([
                'type' => 'REQUEST',
                'ip' => null,
                'user_agent' => ['summary' => null],
                'url' => $metadata['route'],
                'extra' => $metadata,
                'time' => now(),
                'request_id' => $metadata['request_id'],
                'user_id' => $metadata['user_id'],
                'actor_type' => $metadata['actor_type'],
                'method' => $metadata['method'],
                'route_name' => $metadata['route'],
                'status_code' => $metadata['status'],
                'duration_ms' => $metadata['duration_ms'],
                'response_size' => $metadata['response_size'],
            ]);
        } catch (Throwable $error) {
            ObservabilityFailure::report('Request audit persistence failed', $error);
        }
    }

    private function bodySize(Request $request, Response $response): array
    {
        if ($request->isMethod('HEAD') || $response->isInformational()
            || in_array($response->getStatusCode(), [204, 205, 304], true)) {
            return [0, 'empty'];
        }
        if ($response instanceof StreamedResponse) {
            return [null, 'unknown'];
        }
        if ($response instanceof BinaryFileResponse) {
            $length = $response->headers->get('Content-Length');

            return $length !== null && ctype_digit($length)
                ? [(int) $length, 'content_length'] : [null, 'unknown'];
        }

        return [strlen((string) $response->getContent()), 'buffered'];
    }
}
