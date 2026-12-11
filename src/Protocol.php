<?php

declare(strict_types=1);

namespace NordSingleEgress;

/**
 * Wire format for the local socket: one JSON object per line.
 *
 * Request  {"id":"<hex>","op":"request|stats|rotate|pressure","args":{...}}
 * Reply    {"id":"<hex>","ok":true,"result":{...}}
 *          {"id":"<hex>","ok":false,"error":"...","kind":"gate|transport|..."}
 */
final class Protocol
{
    public const MAX_LINE_BYTES = 8_388_608;

    /** Read size for one line chunk; small enough to bound memory per read. */
    private const READ_CHUNK_BYTES = 65_536;

    /**
     * Read one newline-terminated line from a stream, however long it is.
     *
     * A single bounded `fgets()` silently truncates a line longer than its
     * limit, and the truncated JSON then fails far from the cause. This reads
     * until the newline and keeps {@see MAX_LINE_BYTES} as a guard: over it,
     * the failure is named here instead of surfacing as a malformed reply.
     *
     * @param resource $stream
     * @param int $maxBytes line cap in bytes (default MAX_LINE_BYTES)
     * @throws ConnectionLost when the peer closes before a newline
     * @throws EgressException when the line exceeds the cap
     */
    public static function readLine($stream, int $maxBytes = self::MAX_LINE_BYTES): string
    {
        $buffer = '';
        while (true) {
            $chunk = @fgets($stream, self::READ_CHUNK_BYTES);
            if ($chunk === false) {
                // A read timeout is not a closed peer: it is a wedged server or
                // a slow tunnel. Both are ConnectionLost from the caller's
                // point of view, and neither may hang the process.
                $meta = @stream_get_meta_data($stream);
                // The request WAS written before this read: the server may have
                // executed it, so these are not retryable by default.
                if (is_array($meta) && !empty($meta['timed_out'])) {
                    throw new ConnectionLost('line: read timed out waiting for the egress reply', false);
                }
                throw new ConnectionLost($buffer === ''
                    ? 'line: the peer closed before a reply'
                    : 'line: the peer closed mid-line', false);
            }
            $buffer .= $chunk;
            if (str_ends_with($buffer, "\n")) {
                return $buffer;
            }
            if (strlen($buffer) > $maxBytes) {
                throw new EgressException(sprintf(
                    'line: exceeds the %d-byte cap (no newline yet)',
                    $maxBytes,
                ));
            }
        }
    }

    /** @param array<string, mixed> $args */
    public static function encodeRequest(string $id, string $op, array $args = []): string
    {
        return json_encode(
            ['id' => $id, 'op' => $op, 'args' => $args],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ) . "\n";
    }

    /**
     * @param array<string, mixed> $result
     */
    public static function encodeReply(string $id, array $result): string
    {
        return json_encode(
            ['id' => $id, 'ok' => true, 'result' => $result],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ) . "\n";
    }

    public static function encodeError(string $id, string $message, string $kind = 'error'): string
    {
        return json_encode(
            ['id' => $id, 'ok' => false, 'error' => $message, 'kind' => $kind],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ) . "\n";
    }

    /**
     * @return array{id: string, op: string, args: array<string, mixed>}
     */
    public static function decodeRequest(string $line): array
    {
        $raw = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($raw) || !is_string($raw['id'] ?? null) || !is_string($raw['op'] ?? null)) {
            throw new EgressException('malformed request: id and op are required');
        }
        $args = $raw['args'] ?? [];
        if (!is_array($args)) {
            throw new EgressException('malformed request: args must be an object');
        }
        return ['id' => $raw['id'], 'op' => $raw['op'], 'args' => $args];
    }

    /**
     * @return array{id: string, ok: bool, result: array<string, mixed>, error: ?string, kind: ?string}
     */
    public static function decodeReply(string $line): array
    {
        $raw = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
            throw new EgressException('malformed reply: id is required');
        }
        return [
            'id' => $raw['id'],
            'ok' => (bool)($raw['ok'] ?? false),
            'result' => is_array($raw['result'] ?? null) ? $raw['result'] : [],
            'error' => isset($raw['error']) ? (string)$raw['error'] : null,
            'kind' => isset($raw['kind']) ? (string)$raw['kind'] : null,
        ];
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
