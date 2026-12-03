<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An error returned by the Naqi Incentives API (RFC 9457 problem+json), or a
 * transport failure talking to it. `problemCode` is Naqi's stable code
 * (INVALID_QUERY, KEY_EXPIRED, MONTH_NOT_AVAILABLE, SNAPSHOT_EXPIRED, ...).
 * `requestId` is what Naqi asks you to attach when reporting a problem.
 */
class NaqiIncentivesException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?string $problemCode = null,
        public readonly ?string $requestId = null,
        public readonly array $invalidParams = [],
    ) {
        parent::__construct($message, $status);
    }

    public function context(): array
    {
        return [
            'status' => $this->status,
            'code' => $this->problemCode,
            'request_id' => $this->requestId,
            'invalid_params' => $this->invalidParams,
        ];
    }
}
