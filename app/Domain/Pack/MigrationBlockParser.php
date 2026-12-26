<?php

namespace App\Domain\Pack;

use Composer\Semver\Comparator;
use InvalidArgumentException;

/**
 * Parses and SemVer-orders the declarative migration blocks of a manifest.
 */
final class MigrationBlockParser
{
    /**
     * @return list<array{version: string, steps: list<array<string, mixed>>}>
     */
    public function parse(PackManifest $manifest): array
    {
        $blocks = [];
        $versions = [];

        foreach ($manifest->migrations as $filename => $doc) {
            if ($doc === null) {
                throw new InvalidArgumentException("Migration file [{$filename}] is empty.");
            }

            if ($this->isMap($doc) && array_key_exists('migrations', $doc)) {
                $list = $doc['migrations'];

                if (! is_array($list) || ! array_is_list($list)) {
                    throw new InvalidArgumentException("migrations/{$filename}: migrations must be a list.");
                }
            } elseif (is_array($doc) && array_is_list($doc)) {
                $list = $doc;
            } else {
                throw new InvalidArgumentException(
                    "migrations/{$filename}: must contain a list of versioned migration blocks."
                );
            }

            foreach ($list as $b => $block) {
                $path = "migrations/{$filename}[{$b}]";

                if (! $this->isMap($block)) {
                    throw new InvalidArgumentException("{$path}: Migration block must be a mapping.");
                }

                $version = $block['version'] ?? null;

                if (! is_string($version) || preg_match(PackManifestValidator::SEMVER_PATTERN, $version) !== 1) {
                    throw new InvalidArgumentException("{$path}.version: Migration version must be valid SemVer.");
                }

                if (isset($versions[$version])) {
                    throw new InvalidArgumentException("Duplicate migration version [{$version}].");
                }

                $versions[$version] = true;
                $steps = $block['steps'] ?? null;

                if (! is_array($steps) || ! array_is_list($steps) || $steps === []) {
                    throw new InvalidArgumentException("{$path}.steps: Migration block must declare a non-empty steps list.");
                }

                $normalized = [];

                foreach ($steps as $s => $step) {
                    if (! $this->isMap($step)) {
                        throw new InvalidArgumentException("{$path}.steps[{$s}]: Migration step must be a mapping.");
                    }

                    $normalized[] = $step;
                }

                $blocks[] = ['version' => $version, 'steps' => $normalized];
            }
        }

        usort($blocks, static function (array $a, array $b): int {
            if (Comparator::equalTo($a['version'], $b['version'])) {
                return 0;
            }

            return Comparator::greaterThan($a['version'], $b['version']) ? 1 : -1;
        });

        return $blocks;
    }

    private function isMap(mixed $value): bool
    {
        return is_array($value) && ! array_is_list($value);
    }
}
