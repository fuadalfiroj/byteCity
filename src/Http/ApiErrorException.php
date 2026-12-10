<?php
declare(strict_types=1);

namespace NightWatch\Http;

use Exception;

/**
 * Exception representing an HTTP error code + {"error":"<CODE>"} API response.
 */
final class ApiErrorException extends Exception
{
    public function __construct(
        public readonly int $httpStatus,
        public readonly string $errorCode
    ) {
        parent::__construct($errorCode, $httpStatus);
    }

    public function toJson(): string
    {
        return json_encode(
            ['error' => $this->errorCode],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '{"error":"INTERNAL_ERROR"}';
    }
}
