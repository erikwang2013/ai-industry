<?php

namespace App\Domain\Pack;

use JsonException;

/**
 * Validated, resolved industry-pack manifest.
 *
 * The checksum covers the canonical JSON of document(): every manifest field
 * except signature plus all parsed entrypoint documents and migrations. Key
 * order, whitespace, comments and YAML formatting therefore do not affect the
 * checksum, while any semantic content change does.
 */
final class PackManifest
{
    /**
     * @param  array{key: string, label: string, entity: string}  $mainObject
     * @param  array<string, int>  $counts  computed counts from parsed files
     * @param  array<string, int>  $declaredCounts  counts declared in manifest.yaml
     * @param  array<string, string>  $entrypoints
     * @param  list<string>  $capabilitiesRequired
     * @param  array<string, mixed>  $files
     * @param  array<string, mixed>  $migrations
     */
    public function __construct(
        public readonly string $packId,
        public readonly string $name,
        public readonly string $version,
        public readonly string $coreVersionRange,
        public readonly string $description,
        public readonly array $mainObject,
        public readonly array $counts,
        public readonly array $declaredCounts,
        public readonly array $entrypoints,
        public readonly array $capabilitiesRequired,
        public readonly string $schemaCompat,
        public readonly ?string $signature,
        public readonly array $files,
        public readonly array $migrations,
        public readonly string $manifestChecksum,
        public readonly string $directory,
    ) {}

    /**
     * Canonical document stored in B4 manifest jsonb and hashed for the checksum.
     * Signature is intentionally excluded so signing does not change the checksum.
     *
     * @return array<string, mixed>
     */
    public function document(): array
    {
        $document = [
            'pack_id' => $this->packId,
            'name' => $this->name,
            'version' => $this->version,
            'core_version' => $this->coreVersionRange,
            'description' => $this->description,
            'main_object' => $this->mainObject,
            'entrypoints' => $this->entrypoints,
            'capabilities_required' => $this->capabilitiesRequired,
            'schema_compat' => $this->schemaCompat,
            'files' => $this->files,
            'migrations' => $this->migrations,
        ];

        if ($this->declaredCounts !== []) {
            $document['counts'] = $this->declaredCounts;
        }

        return $document;
    }

    public function canonicalJson(): string
    {
        return self::canonicalJsonEncode($this->document());
    }

    public function checksum(): string
    {
        return $this->manifestChecksum;
    }

    /**
     * Recursively sorts associative-array keys; list order is preserved.
     */
    public static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalize($item), $value);
        }

        $keys = array_map(static fn (int|string $key): string => (string) $key, array_keys($value));
        sort($keys, SORT_STRING);

        $sorted = [];

        foreach ($keys as $key) {
            $sorted[$key] = self::canonicalize($value[$key]);
        }

        return $sorted;
    }

    /**
     * @param  array<mixed>  $document
     *
     * @throws JsonException
     */
    public static function canonicalJsonEncode(array $document): string
    {
        return json_encode(
            self::canonicalize($document),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @param  array<mixed>  $document
     */
    public static function checksumFor(array $document): string
    {
        return hash('sha256', self::canonicalJsonEncode($document));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function entities(): array
    {
        return $this->records('entities', 'entities');
    }

    /**
     * @return array<string, mixed>
     */
    public function states(): array
    {
        $doc = $this->files['states'] ?? null;

        return is_array($doc) ? $doc : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function roles(): array
    {
        return $this->records('roles', 'roles');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forms(): array
    {
        return $this->records('forms', 'forms');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function automations(): array
    {
        return $this->records('automations', 'automations');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function agents(): array
    {
        return $this->records('agents', 'agents');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function dashboards(): array
    {
        return $this->records('dashboards', 'dashboards');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function dictionaries(): array
    {
        return $this->records('dictionaries', 'dictionaries');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function codingRules(): array
    {
        return $this->records('coding_rules', 'coding_rules');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pokaYoke(): array
    {
        return [...$this->records('poka_yoke', 'poka_yoke'), ...$this->records('poka_yoke', 'rules')];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function records(string $file, string $key): array
    {
        $doc = $this->files[$file] ?? null;

        if (! is_array($doc)) {
            return [];
        }

        $list = $doc[$key] ?? null;

        if (! is_array($list)) {
            return [];
        }

        return array_values(array_filter($list, 'is_array'));
    }
}
