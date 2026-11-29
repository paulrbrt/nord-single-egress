<?php

declare(strict_types=1);

namespace NordSingleEgress;

/** One HTTP answer, transport-independent. */
final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        public readonly float $seconds,
    ) {
    }

    public function header(string $name): ?string
    {
        $lower = strtolower($name);
        foreach ($this->headers as $key => $value) {
            if (strtolower($key) === $lower) {
                return $value;
            }
        }
        return null;
    }

    public function isOk(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** A throttle answer: the provider answered but gave us nothing. */
    public function isEmptyAnswer(): bool
    {
        return $this->body === '';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'headers' => $this->headers,
            'body' => $this->body,
            'seconds' => round($this->seconds, 3),
        ];
    }
}
