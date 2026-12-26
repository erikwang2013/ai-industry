<?php

namespace App\Domain\Feature;

use RuntimeException;

final class FeatureDisabledException extends RuntimeException
{
    public readonly string $errorCode;

    public readonly int $httpStatus;

    public function __construct(
        public readonly string $feature,
        ?string $message = null,
    ) {
        $this->errorCode = 'FEATURE_DISABLED';
        $this->httpStatus = 503;
        parent::__construct($message ?? "Feature [{$feature}] is disabled.");
    }
}
