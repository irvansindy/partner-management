<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class SecurityAlertEvent
{
    use Dispatchable;

    public array $alert;

    /** @param array $alert Sanitized snapshot from SecurityLogHelper. */
    public function __construct(array $alert)
    {
        $context = array_intersect_key($alert['extra'] ?? [], array_flip([
            'request_id', 'route', 'method', 'ip_hash', 'reason', 'attempts',
        ]));
        $this->alert = [
            'time'       => $alert['time'] ?? null,
            'type'       => $alert['type'] ?? '-',
            'request_id' => $context['request_id'] ?? null,
            'ip'         => null,
            'ip_hash'    => $context['ip_hash'] ?? null,
            'user_agent' => null,
            'url'        => null,
            'extra'      => $context,
        ];
    }
}
