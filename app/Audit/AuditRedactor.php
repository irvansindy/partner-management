<?php

namespace App\Audit;

class AuditRedactor
{
    private array $sensitiveFields;

    public function __construct(?array $sensitiveFields = null)
    {
        $this->sensitiveFields = array_map(
            fn ($field) => $this->normalize($field),
            $sensitiveFields ?? config('audit.sensitive_fields', [])
        );
    }

    public function redact(array $data): array
    {
        $redacted = [];

        foreach ($data as $key => $value) {
            if ($this->isSensitive((string) $key)) {
                $redacted[$key] = '[REDACTED]';
                continue;
            }

            $redacted[$key] = is_array($value)
                ? $this->redact($value)
                : ((is_object($value) || is_resource($value)) ? '[REDACTED]' : $value);
        }

        return $redacted;
    }

    public function isSensitive(string $field): bool
    {
        foreach (preg_split('/[.\[\]]+/', $field, -1, PREG_SPLIT_NO_EMPTY) as $segment) {
            if (in_array($this->normalize($segment), $this->sensitiveFields, true)) {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $field): string
    {
        return strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $field));
    }
}
