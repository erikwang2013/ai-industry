<?php

namespace App\Domain\Pack;

use RuntimeException;

class PackValidationException extends RuntimeException
{
    public function __construct(public readonly ValidationResult $result)
    {
        $first = $result->errors[0] ?? null;

        parent::__construct(
            $first === null
                ? 'Pack validation failed.'
                : "Pack validation failed: [{$first->code}] {$first->path}: {$first->message}"
        );
    }
}
