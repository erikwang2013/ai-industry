<?php

declare(strict_types=1);

/**
 * Offline CycloneDX 1.4 SBOM generator from composer.lock (preferred) or
 * vendor/composer/installed.json. Usage:
 *   php scripts/security/generate-sbom.php [--output=path]
 */
$root = dirname(__DIR__, 2);
$output = null;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--output=')) {
        $output = substr($arg, strlen('--output='));
    }
}

$packages = [];
$lockPath = $root.'/composer.lock';

if (is_file($lockPath)) {
    $lock = json_decode((string) file_get_contents($lockPath), true);

    if (! is_array($lock)) {
        fwrite(STDERR, "Invalid composer.lock JSON.\n");
        exit(2);
    }

    foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
        if (is_array($package) && isset($package['name'], $package['version'])) {
            $packages[] = [
                'name' => (string) $package['name'],
                'version' => ltrim((string) $package['version'], 'v'),
                'license' => is_array($package['license'] ?? null) ? $package['license'] : [],
            ];
        }
    }
} else {
    $installedPath = $root.'/vendor/composer/installed.json';

    if (! is_file($installedPath)) {
        fwrite(STDERR, "Neither composer.lock nor vendor/composer/installed.json found.\n");
        exit(2);
    }

    $installed = json_decode((string) file_get_contents($installedPath), true);
    $items = is_array($installed['packages'] ?? null) ? $installed['packages'] : (is_array($installed) ? $installed : []);

    foreach ($items as $package) {
        if (is_array($package) && isset($package['name'], $package['version'])) {
            $packages[] = [
                'name' => (string) $package['name'],
                'version' => ltrim((string) $package['version'], 'v'),
                'license' => is_array($package['license'] ?? null) ? $package['license'] : [],
            ];
        }
    }
}

usort($packages, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

$components = array_map(static fn (array $package): array => array_filter([
    'type' => 'library',
    'name' => $package['name'],
    'version' => $package['version'],
    'purl' => 'pkg:composer/'.$package['name'].'@'.$package['version'],
    'licenses' => $package['license'] === [] ? null : array_map(
        static fn (string $license): array => ['license' => ['id' => $license]],
        $package['license'],
    ),
]), $packages);

$appVersion = 'dev';

if (is_file($root.'/config/app.php')) {
    $appConfig = (string) file_get_contents($root.'/config/app.php');

    if (preg_match("/'version'\\s*=>\\s*env\\('APP_VERSION',\\s*'([^']+)'\\)/", $appConfig, $matches) === 1) {
        $appVersion = $matches[1];
    }
}

$sbom = [
    'bomFormat' => 'CycloneDX',
    'specVersion' => '1.4',
    'version' => 1,
    'metadata' => [
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        'tools' => [['vendor' => 'ai-industry', 'name' => 'generate-sbom.php', 'version' => '1.0']],
        'component' => [
            'type' => 'application',
            'name' => 'ai-industry',
            'version' => $appVersion,
            'bom-ref' => 'pkg:composer/ai-industry@'.$appVersion,
        ],
    ],
    'components' => $components,
];

$json = json_encode($sbom, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

if ($output !== null) {
    $dir = dirname($output);

    if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
        fwrite(STDERR, "Unable to create output directory: {$dir}\n");
        exit(2);
    }

    if (file_put_contents($output, $json) === false) {
        fwrite(STDERR, "Unable to write SBOM to {$output}\n");
        exit(2);
    }

    fwrite(STDOUT, "SBOM written to {$output} (".count($components)." components)\n");
} else {
    fwrite(STDOUT, $json);
}

exit(0);
