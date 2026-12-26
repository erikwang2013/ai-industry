#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Support\Copyright;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$outputArg = $argv[1] ?? null;

if ($outputArg === '--help' || $outputArg === '-h') {
    fwrite(STDOUT, "Usage: php scripts/obfuscate-release.php [output-dir]\n");
    fwrite(STDOUT, "Copies runtime files, strips PHP comments/whitespace and writes build-manifest.json.\n");
    exit(0);
}

$output = $outputArg === null || $outputArg === ''
    ? $root.'/build/obfuscated'
    : $outputArg;

if (! str_starts_with($output, '/')) {
    $output = getcwd().'/'.$output;
}

$output = rtrim($output, '/');

if ($output === $root || $output === '') {
    fwrite(STDERR, "Refusing to write into the source root.\n");
    exit(1);
}

if (file_exists($output)) {
    if (! is_dir($output) || count(scandir($output) ?: []) > 2) {
        fwrite(STDERR, "Output directory exists and is not empty: {$output}\n");
        exit(1);
    }
} elseif (! mkdir($output, 0755, true) && ! is_dir($output)) {
    fwrite(STDERR, "Unable to create output directory: {$output}\n");
    exit(1);
}

$copyPaths = [
    'app',
    'bootstrap',
    'config',
    'database',
    'public',
    'resources',
    'routes',
    'artisan',
    'composer.json',
    'composer.lock',
    'README.md',
    'README.en.md',
    'LICENSE',
    'NOTICE',
];

$obfuscateRoots = ['app', 'bootstrap', 'config', 'database', 'routes'];
$manifestFiles = [];
$obfuscatedCount = 0;

$strip = static function (string $code): string {
    $out = '';

    foreach (token_get_all($code) as $token) {
        if (is_string($token)) {
            $out .= $token;

            continue;
        }

        [$id, $text] = $token;

        if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
            continue;
        }

        if ($id === T_WHITESPACE) {
            $out .= ' ';

            continue;
        }

        $out .= $text;
    }

    return $out;
};

$lint = static function (string $code): void {
    $tmp = tempnam(sys_get_temp_dir(), 'obf-lint-');

    if ($tmp === false) {
        throw new RuntimeException('Unable to create temporary lint file.');
    }

    try {
        file_put_contents($tmp, $code);
        $lines = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($tmp).' 2>&1', $lines, $status);

        if ($status !== 0) {
            throw new RuntimeException('Syntax check failed: '.implode("\n", $lines));
        }
    } finally {
        @unlink($tmp);
    }
};

$copyFile = static function (string $source, string $target, bool $obfuscate) use ($root, $strip, $lint, &$manifestFiles, &$obfuscatedCount): void {
    $rel = ltrim(substr($source, strlen($root)), '/');
    $dir = dirname($target);

    if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
        throw new RuntimeException("Unable to create directory: {$dir}");
    }

    $contents = file_get_contents($source);

    if ($contents === false) {
        throw new RuntimeException("Unable to read: {$source}");
    }

    if ($obfuscate && strtolower(pathinfo($source, PATHINFO_EXTENSION)) === 'php') {
        $contents = $strip($contents);
        $lint($contents);
        $obfuscatedCount++;
    }

    if (file_put_contents($target, $contents) === false) {
        throw new RuntimeException("Unable to write: {$target}");
    }

    @chmod($target, fileperms($source) & 0777);

    $manifestFiles[$rel] = [
        'source_sha256' => hash('sha256', (string) file_get_contents($source)),
        'output_sha256' => hash('sha256', $contents),
        'obfuscated' => $obfuscate && strtolower(pathinfo($source, PATHINFO_EXTENSION)) === 'php',
    ];
};

$copyTree = null;
$copyTree = static function (string $relative, bool $obfuscate) use ($root, $output, $copyFile, &$copyTree): void {
    $source = $root.'/'.$relative;
    $target = $output.'/'.$relative;

    if (! file_exists($source)) {
        return;
    }

    if (is_file($source)) {
        $copyFile($source, $target, $obfuscate);

        return;
    }

    if (! is_dir($target) && ! mkdir($target, 0755, true) && ! is_dir($target)) {
        throw new RuntimeException("Unable to create directory: {$target}");
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $item) {
        $itemRel = ltrim(substr($item->getPathname(), strlen($root)), '/');
        $itemTarget = $output.'/'.$itemRel;

        if ($item->isDir()) {
            if (! is_dir($itemTarget) && ! mkdir($itemTarget, 0755, true) && ! is_dir($itemTarget)) {
                throw new RuntimeException("Unable to create directory: {$itemTarget}");
            }

            continue;
        }

        $inObfuscateRoot = false;
        foreach (['app', 'bootstrap', 'config', 'database', 'routes'] as $obfRoot) {
            if ($itemRel === $obfRoot || str_starts_with($itemRel, $obfRoot.'/')) {
                $inObfuscateRoot = $obfuscate;
                break;
            }
        }

        $copyFile($item->getPathname(), $itemTarget, $inObfuscateRoot);
    }
};

try {
    foreach ($copyPaths as $relative) {
        $obfuscate = in_array($relative, $obfuscateRoots, true);
        $copyTree($relative, $obfuscate);
    }

    $manifest = [
        'generated_at' => gmdate('c'),
        'php_version' => PHP_VERSION,
        'files' => $manifestFiles,
        'obfuscated_php_files' => $obfuscatedCount,
        'watermark' => Copyright::watermark(),
        'sealed_copyright' => Copyright::sealed(),
        'copyright_sha256' => hash('sha256', Copyright::url()),
    ];

    file_put_contents(
        $output.'/build-manifest.json',
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
    );

    fwrite(STDOUT, json_encode([
        'output' => $output,
        'files' => count($manifestFiles),
        'obfuscated_php_files' => $obfuscatedCount,
        'watermark' => $manifest['watermark'],
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}
