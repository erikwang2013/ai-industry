<?php

namespace App\Domain\Pack;

use JsonException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Reads a pack directory into raw parsed documents without trusting paths.
 *
 * User-facing problems (missing files, malformed YAML/JSON, traversal or
 * symlink escapes, non-declarative files in migrations/) become ValidationIssue
 * entries; raw parser exceptions never escape.
 */
class PackLoader
{
    public const ENTRYPOINTS = [
        'entities',
        'states',
        'roles',
        'forms',
        'automations',
        'agents',
        'dashboards',
        'dictionaries',
        'coding_rules',
        'poka_yoke',
        'seed',
    ];

    public function __construct(private readonly ?string $packsPath = null) {}

    /**
     * Loads and validates a pack, returning the resolved manifest.
     *
     * @throws PackValidationException
     */
    public function load(string $path): PackManifest
    {
        $source = $this->loadSource($path);
        $validator = new PackManifestValidator($this);

        return $validator->validateSource($source)->requireManifest();
    }

    public function loadSource(string $path): PackSource
    {
        $issues = [];
        $directory = $this->resolveDirectory($path);

        if ($directory === null) {
            $issues[] = new ValidationIssue(
                'PK-FILE-001',
                'manifest.yaml',
                "Pack directory or manifest not found for [{$path}].",
            );

            return new PackSource($path, null, [], [], $issues);
        }

        $manifestPath = $directory.'/manifest.yaml';
        $realManifest = realpath($manifestPath);

        if ($realManifest === false) {
            $issues[] = is_link($manifestPath)
                ? new ValidationIssue('PK-PATH-001', 'manifest.yaml', 'manifest.yaml symlink cannot be resolved inside the pack directory.')
                : new ValidationIssue('PK-FILE-001', 'manifest.yaml', 'manifest.yaml does not exist.');

            return new PackSource($directory, null, [], [], $issues);
        }

        if (! is_file($realManifest)) {
            $issues[] = new ValidationIssue('PK-FILE-001', 'manifest.yaml', 'manifest.yaml does not exist.');

            return new PackSource($directory, null, [], [], $issues);
        }

        if (! $this->isWithin($realManifest, $directory)) {
            $issues[] = new ValidationIssue('PK-PATH-001', 'manifest.yaml', 'manifest.yaml resolves outside the pack directory.');

            return new PackSource($directory, null, [], [], $issues);
        }

        $manifest = $this->parseFile($realManifest, 'manifest.yaml', $issues);

        if (! is_array($manifest) || array_is_list($manifest)) {
            if ($issues === []) {
                $issues[] = new ValidationIssue(
                    'PK-MANIFEST-001',
                    'manifest.yaml',
                    'manifest.yaml must contain a mapping.',
                );
            }

            return new PackSource($directory, null, [], [], $issues);
        }

        $files = [];
        $entrypoints = $manifest['entrypoints'] ?? null;

        if (is_array($entrypoints)) {
            foreach ($entrypoints as $key => $relative) {
                if (! is_string($key) || ! in_array($key, self::ENTRYPOINTS, true) || ! is_string($relative)) {
                    // Shape/unknown-key errors are reported by the validator.
                    continue;
                }

                $displayPath = "entrypoints.{$key}";
                $resolved = $this->resolvePackFile($directory, $relative, $displayPath, $issues);

                if ($resolved === null) {
                    continue;
                }

                $files[$key] = $this->parseFile($resolved, $displayPath, $issues);
            }
        }

        $migrations = $this->loadMigrations($directory, $issues);

        return new PackSource($directory, $manifest, $files, $migrations, $issues);
    }

    /**
     * @param  list<ValidationIssue>  $issues
     * @return array<string, mixed>
     */
    private function loadMigrations(string $directory, array &$issues): array
    {
        $migrationsDir = $directory.'/migrations';

        if (! is_dir($migrationsDir)) {
            return [];
        }

        $realMigrations = realpath($migrationsDir);

        if ($realMigrations === false || ! $this->isWithin($realMigrations, $directory)) {
            $issues[] = new ValidationIssue('PK-PATH-001', 'migrations', 'migrations/ escapes the pack directory.');

            return [];
        }

        $entries = scandir($realMigrations);

        if ($entries === false) {
            $issues[] = new ValidationIssue('PK-019', 'migrations', 'Unable to read migrations directory.');

            return [];
        }

        sort($entries, SORT_STRING);

        $migrations = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $full = $realMigrations.'/'.$entry;
            $displayPath = "migrations/{$entry}";

            if (is_dir($full)) {
                $issues[] = new ValidationIssue('PK-019', $displayPath, 'Subdirectories are not allowed in migrations/.');

                continue;
            }

            $extension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));

            if (! in_array($extension, ['yaml', 'yml', 'json'], true)) {
                $issues[] = new ValidationIssue(
                    'PK-019',
                    $displayPath,
                    'Only declarative .yaml/.yml/.json migration files are allowed; executable or SQL files are rejected.',
                );

                continue;
            }

            $realFile = realpath($full);

            if ($realFile === false || ! $this->isWithin($realFile, $directory)) {
                $issues[] = new ValidationIssue('PK-PATH-001', $displayPath, 'Migration file escapes the pack directory.');

                continue;
            }

            $migrations[$entry] = $this->parseFile($realFile, $displayPath, $issues);
        }

        return $migrations;
    }

    /**
     * @param  list<ValidationIssue>  $issues
     */
    private function resolvePackFile(string $directory, string $relative, string $displayPath, array &$issues): ?string
    {
        if (! PackPath::isSafeRelative($relative)) {
            $issues[] = new ValidationIssue(
                'PK-PATH-001',
                $displayPath,
                "Unsafe pack file path [{$relative}]: only relative paths inside the pack directory are allowed.",
            );

            return null;
        }

        $full = $directory.'/'.$relative;
        $real = realpath($full);

        if ($real === false || ! is_file($real)) {
            $issues[] = new ValidationIssue('PK-FILE-001', $displayPath, "Referenced file [{$relative}] does not exist.");

            return null;
        }

        if (! $this->isWithin($real, $directory)) {
            $issues[] = new ValidationIssue(
                'PK-PATH-001',
                $displayPath,
                "Referenced file [{$relative}] resolves outside the pack directory.",
            );

            return null;
        }

        $extension = strtolower(pathinfo($real, PATHINFO_EXTENSION));

        if (! in_array($extension, ['yaml', 'yml', 'json'], true)) {
            $issues[] = new ValidationIssue(
                'PK-FILE-002',
                $displayPath,
                "Unsupported file type for [{$relative}]: expected .yaml, .yml or .json.",
            );

            return null;
        }

        return $real;
    }

    /**
     * @param  list<ValidationIssue>  $issues
     */
    private function parseFile(string $path, string $displayPath, array &$issues): mixed
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        try {
            if ($extension === 'json') {
                $contents = file_get_contents($path);

                if ($contents === false) {
                    $issues[] = new ValidationIssue('PK-FILE-001', $displayPath, 'Unable to read file.');

                    return null;
                }

                return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            }

            return Yaml::parseFile($path);
        } catch (ParseException $exception) {
            $line = $exception->getParsedLine();

            $issues[] = new ValidationIssue(
                'PK-FILE-002',
                $displayPath,
                $line > 0 ? "Malformed YAML at line {$line}." : 'Malformed YAML document.',
            );
        } catch (JsonException) {
            $issues[] = new ValidationIssue('PK-FILE-002', $displayPath, 'Malformed JSON document.');
        } catch (Throwable) {
            $issues[] = new ValidationIssue('PK-FILE-001', $displayPath, 'Unable to read file.');
        }

        return null;
    }

    private function resolveDirectory(string $path): ?string
    {
        $candidate = $path;

        if (! is_dir($candidate) && preg_match('/^[A-Za-z][A-Za-z0-9_]{1,15}$/', $path) === 1) {
            $base = rtrim($this->packsPath ?? (string) config('pack.packs_path', base_path('packs')), '/');
            $lower = $base.'/'.strtolower($path);

            if (is_dir($lower)) {
                $candidate = $lower;
            } elseif (preg_match('/^[A-Z][A-Z0-9_]{1,15}$/', $path) === 1 && is_dir($base.'/'.$path)) {
                $candidate = $base.'/'.$path;
            }
        }

        if (is_file($candidate) && basename($candidate) === 'manifest.yaml') {
            $candidate = dirname($candidate);
        }

        if (! is_dir($candidate)) {
            return null;
        }

        $real = realpath($candidate);

        return $real === false ? null : $real;
    }

    private function isWithin(string $path, string $directory): bool
    {
        return $path === $directory || str_starts_with($path, $directory.'/');
    }
}
