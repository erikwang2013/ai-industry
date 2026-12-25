<?php

// Worktree vendor/ is symlinked to the main repo, so Composer's App\ PSR-4 prefix
// resolves to the main repo. Prepend a worktree-local fallback for App\ classes.
spl_autoload_register(static function (string $class): void {
    if (! str_starts_with($class, 'App\\')) {
        return;
    }

    $file = dirname(__DIR__, 2).'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';

    if (is_file($file)) {
        require_once $file;
    }
}, true, true);
