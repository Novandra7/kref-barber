<?php

namespace App\Exceptions;

use RuntimeException;

class DokuRefundUnsupportedException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $responseCode = null,
        public readonly ?array $providerResponse = null,
    ) {
        parent::__construct($message);
    }
}
