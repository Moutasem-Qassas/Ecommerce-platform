<?php

namespace App\Modules\Shared\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

final class RedactSensitiveData implements ProcessorInterface
{
    public const MASK = '[REDACTED]';

    private const SENSITIVE_KEY = '/pass(word)?|secret|token|authorization|api[_-]?key|cookie|credential/i';

    private const PATTERNS = [
        '/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i' => 'Bearer '.self::MASK,
        '/eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+/' => self::MASK,
        '/("?(?:password|passwd|token|secret)"?\s*[:=]\s*)"?[^"\s,&}]+"?/i' => '$1'.self::MASK,
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->scrub($record->message),
            context: $this->redact($record->context),
            extra: $this->redact($record->extra),
        );
    }

    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key)) {
                $data[$key] = self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            } elseif (is_string($value)) {
                $data[$key] = $this->scrub($value);
            }
        }

        return $data;
    }

    private function scrub(string $text): string
    {
        return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text) ?? $text;
    }
}
