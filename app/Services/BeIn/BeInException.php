<?php

namespace App\Services\BeIn;

use RuntimeException;

/**
 * be-in API call failed or returned something we cannot use.
 */
class BeInException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message, $status ?? 0);
    }
}
