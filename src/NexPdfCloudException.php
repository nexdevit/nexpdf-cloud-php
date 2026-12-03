<?php

declare(strict_types=1);

namespace Nexdevit\NexPdfCloud;

/**
 * The single error type of the client.
 *
 * `getCode()` stays the HTTP status (0 for client-side and network errors), as for every PHP
 * exception. The API's error code string is `$e->code` (read from outside the class) or
 * `$e->errorCode`. PHP's `Exception::$code` cannot be redeclared as a string, so `code` is served
 * by a magic getter.
 *
 * @property-read string $code The API's `error.code`, or `missing_api_key`, `invalid_request`,
 *                             `network`, `http_<status>`.
 */
final class NexPdfCloudException extends \RuntimeException
{
    /** HTTP status, 0 for client-side and network errors. */
    public readonly int $status;

    /** The API's error code string (same value as `$e->code`). */
    public readonly string $errorCode;

    /** The request id, from the body's `request_id` or the `x-request-id` header. */
    public readonly ?string $requestId;

    /** Seconds from the `Retry-After` header, when the response had one. */
    public readonly ?int $retryAfter;

    public function __construct(
        int $status,
        string $code,
        string $message,
        ?string $requestId = null,
        ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
        $this->status = $status;
        $this->errorCode = $code;
        $this->requestId = $requestId;
        $this->retryAfter = $retryAfter;
    }

    public function __get(string $name): mixed
    {
        if ($name === 'code') {
            return $this->errorCode;
        }
        trigger_error('Undefined property: ' . self::class . '::$' . $name, E_USER_WARNING);
        return null;
    }

    public function __isset(string $name): bool
    {
        return $name === 'code';
    }
}
