<?php

namespace App\Domain\Pack;

use App\Models\PackRegistry;

/**
 * Rebuilds a PackManifest from a B4 pack_registry row.
 *
 * The stored manifest document excludes signature/counts/checksum; those come
 * from the row columns. Directory is empty because installed packs never read
 * files from disk.
 */
final class PackManifestHydrator
{
    public static function hydrate(PackRegistry $row): PackManifest
    {
        $document = $row->manifest;
        $main = self::mixedMap($document['main_object'] ?? null);

        return new PackManifest(
            packId: self::stringOr($document['pack_id'] ?? null, $row->pack_id),
            name: self::stringOr($document['name'] ?? null, $row->name),
            version: self::stringOr($document['version'] ?? null, $row->version),
            coreVersionRange: self::stringOr($document['core_version'] ?? null, $row->core_version_range),
            description: self::stringOr($document['description'] ?? null, ''),
            mainObject: [
                'key' => self::stringOr($main['key'] ?? null, ''),
                'label' => self::stringOr($main['label'] ?? null, ''),
                'entity' => self::stringOr($main['entity'] ?? null, ''),
            ],
            counts: self::intMap($row->counts),
            declaredCounts: self::intMap($document['counts'] ?? null),
            entrypoints: self::stringMap($document['entrypoints'] ?? null),
            capabilitiesRequired: self::stringList($document['capabilities_required'] ?? null),
            schemaCompat: self::stringOr($document['schema_compat'] ?? null, ''),
            signature: $row->signature,
            files: self::mixedMap($document['files'] ?? null),
            migrations: self::mixedMap($document['migrations'] ?? null),
            manifestChecksum: $row->manifest_checksum,
            directory: '',
        );
    }

    private static function stringOr(mixed $value, string $fallback): string
    {
        return is_string($value) ? $value : $fallback;
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value): array
    {
        $result = [];

        if (! is_array($value)) {
            return $result;
        }

        foreach ($value as $key => $item) {
            if (is_string($key) && is_string($item)) {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    /**
     * @return array<string, int>
     */
    private static function intMap(mixed $value): array
    {
        $result = [];

        if (! is_array($value)) {
            return $result;
        }

        foreach ($value as $key => $item) {
            if (is_string($key) && is_int($item)) {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function mixedMap(mixed $value): array
    {
        $result = [];

        if (! is_array($value)) {
            return $result;
        }

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        $result = [];

        if (! is_array($value)) {
            return $result;
        }

        foreach ($value as $item) {
            if (is_string($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
