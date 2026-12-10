<?php
declare(strict_types=1);

namespace NightWatch\Http;

/**
 * Emits strict JSON HTTP responses.
 */
final class Response
{
    public static function json(int $status, string $jsonBody): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo $jsonBody;
    }

    public static function encode(array $payload): string
    {
        return json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '{}';
    }

    public static function ackJson(): string
    {
        return '{"decision":"ACK","reason_codes":["NONE"],"matched_rules":[],"actions":[]}';
    }
}
