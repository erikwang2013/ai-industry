<?php

namespace App\Domain\Pack;

final class PackSource
{
    /**
     * @param  array<mixed>|null  $manifest  parsed manifest.yaml (null when missing/unparseable/non-mapping)
     * @param  array<string, mixed>  $files  entrypoint key => parsed document (only declared entrypoints)
     * @param  array<string, mixed>  $migrations  filename => parsed migration document
     * @param  list<ValidationIssue>  $issues  loader-level errors (missing files, YAML/JSON parse, unsafe paths)
     */
    public function __construct(
        public readonly string $directory,
        public readonly ?array $manifest,
        public readonly array $files,
        public readonly array $migrations,
        public readonly array $issues,
    ) {}
}
