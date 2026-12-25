<?php

namespace App\Domain\Pack;

use RuntimeException;

class PackPublishException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?ValidationResult $validation = null,
    ) {
        parent::__construct($message);
    }
}
