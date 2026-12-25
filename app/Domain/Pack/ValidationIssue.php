<?php

namespace App\Domain\Pack;

final class ValidationIssue
{
    public function __construct(
        public readonly string $code,
        public readonly string $path,
        public readonly string $message,
    ) {}

    /**
     * @return array{code: string, path: string, message: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'path' => $this->path,
            'message' => $this->message,
        ];
    }
}
