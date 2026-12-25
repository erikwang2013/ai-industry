<?php

namespace App\Domain\Pack;

final class ValidationResult
{
    /**
     * @param  list<ValidationIssue>  $errors
     * @param  list<ValidationIssue>  $warnings
     */
    public function __construct(
        public readonly array $errors,
        public readonly array $warnings = [],
        public readonly ?PackManifest $manifest = null,
    ) {}

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    public function requireManifest(): PackManifest
    {
        if (! $this->isValid() || $this->manifest === null) {
            throw new PackValidationException($this);
        }

        return $this->manifest;
    }

    /**
     * @return list<string>
     */
    public function errorCodes(): array
    {
        $codes = [];

        foreach ($this->errors as $error) {
            if (! in_array($error->code, $codes, true)) {
                $codes[] = $error->code;
            }
        }

        return $codes;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $manifest = $this->manifest;

        return [
            'valid' => $this->isValid(),
            'pack_id' => $manifest?->packId,
            'name' => $manifest?->name,
            'version' => $manifest?->version,
            'manifest_checksum' => $manifest?->manifestChecksum,
            'counts' => $manifest?->counts,
            'errors' => array_map(static fn (ValidationIssue $issue): array => $issue->toArray(), $this->errors),
            'warnings' => array_map(static fn (ValidationIssue $issue): array => $issue->toArray(), $this->warnings),
        ];
    }
}
