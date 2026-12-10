<?php
declare(strict_types=1);

namespace NightWatch\Http;

use JsonException;
use stdClass;

/**
 * Decodes incoming JSON payloads while preserving object vs array and int vs float distinctions.
 */
final class Request
{
    /**
     * Decode raw HTTP body strictly as a JSON object (stdClass).
     *
     * @throws ApiErrorException 400 MALFORMED_JSON
     */
    public static function decodeJsonObject(string $rawBody): stdClass
    {
        if (trim($rawBody) === '') {
            throw new ApiErrorException(400, 'MALFORMED_JSON');
        }

        try {
            $decoded = json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiErrorException(400, 'MALFORMED_JSON');
        }

        if (!($decoded instanceof stdClass)) {
            throw new ApiErrorException(400, 'MALFORMED_JSON');
        }

        return $decoded;
    }

    /**
     * Compute deterministic SHA-256 hash over canonicalized JSON (key-sorted objects, exact types,
     * excluding top-level envelope received_at which may differ on duplicate deliveries).
     */
    public static function canonicalHash(stdClass $obj): string
    {
        $normalized = self::normalizeForHash($obj, true);
        $json = json_encode(
            $normalized,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
        return hash('sha256', $json === false ? '' : $json);
    }

    private static function normalizeForHash(mixed $value, bool $isRoot = false): mixed
    {
        if ($value instanceof stdClass) {
            $props = get_object_vars($value);
            if ($isRoot) {
                unset($props['received_at']);
            }
            ksort($props, SORT_STRING);
            $out = new stdClass();
            foreach ($props as $k => $v) {
                $out->{$k} = self::normalizeForHash($v, false);
            }
            return $out;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $item) {
                $out[] = self::normalizeForHash($item, false);
            }
            return $out;
        }
        return $value;
    }
}
