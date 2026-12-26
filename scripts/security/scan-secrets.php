<?php

declare(strict_types=1);

/**
 * Repository secret scanner (no network, no dependencies). Scans tracked source
 * and config paths for private keys, cloud/API tokens and hard-coded secrets.
 * Usage: php scripts/security/scan-secrets.php [root-dir]
 */
$root = realpath($argv[1] ?? dirname(__DIR__, 2));

if ($root === false) {
    fwrite(STDERR, "Repository root not found.\n");
    exit(2);
}

$excludedDirs = [
    '.git' => true, 'vendor' => true, 'node_modules' => true, 'storage' => true,
    'public' => true, 'docs' => true, 'site' => true, 'tests' => true,
    'build' => true, '.claude' => true, '.claude-flow' => true, '.agents' => true, '.swarm' => true,
];

$patterns = [
    'private_key' => '/-----BEGIN (?:RSA |EC |DSA |OPENSSH )?PRIVATE KEY-----/',
    'aws_access_key' => '/\bAKIA[0-9A-Z]{16}\b/',
    'api_key_sk' => '/\bsk-[A-Za-z0-9]{20,}\b/',
    'github_token' => '/\bgh[pousr]_[A-Za-z0-9]{30,}\b/',
    'slack_token' => '/\bxox[baprs]-[A-Za-z0-9-]{10,}\b/',
    'hardcoded_secret' => '/(?<![.\w$])(?:password|passwd|secret|api_key|apiKey|access_token|auth_token)\b\s*[:=]\s*[\'"][^\'"\s]{12,}[\'"]/i',
];

$allowLines = [
    '/REDACTED/i',
    '/\*\*\*\*/',
    '/example|placeholder|your[-_]?/i',
];

$findings = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $current) use ($excludedDirs): bool {
            if ($current->isDir()) {
                return ! isset($excludedDirs[$current->getFilename()]);
            }

            return true;
        }
    )
);

foreach ($iterator as $file) {
    if (! $file instanceof SplFileInfo || ! $file->isFile()) {
        continue;
    }

    $name = $file->getFilename();

    if (str_starts_with($name, '.env') || $name === 'composer.lock' || $name === 'package-lock.json') {
        continue;
    }

    $extension = strtolower($file->getExtension());

    if (! in_array($extension, ['php', 'ts', 'js', 'vue', 'yml', 'yaml', 'json', 'sh', 'conf', 'ini', 'md'], true)) {
        continue;
    }

    $relative = ltrim(substr($file->getPathname(), strlen($root)), DIRECTORY_SEPARATOR);
    $content = @file_get_contents($file->getPathname());

    if (! is_string($content)) {
        continue;
    }

    foreach (explode("\n", $content) as $index => $line) {
        $allowed = false;

        foreach ($allowLines as $allow) {
            if (preg_match($allow, $line) === 1) {
                $allowed = true;
                break;
            }
        }

        if ($allowed) {
            continue;
        }

        foreach ($patterns as $type => $pattern) {
            if (preg_match($pattern, $line) === 1) {
                $findings[] = sprintf('%s:%d [%s]', $relative, $index + 1, $type);
            }
        }
    }
}

if ($findings === []) {
    fwrite(STDOUT, "Secret scan passed: no high-confidence secrets found.\n");
    exit(0);
}

fwrite(STDERR, "Potential secrets detected:\n");

foreach ($findings as $finding) {
    fwrite(STDERR, '  - '.$finding."\n");
}

exit(1);
