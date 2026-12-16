<?php

declare(strict_types=1);

/**
 * Packages the Laravel backend for Hostinger shared hosting into deploy/api.zip.
 *
 * - Copies the project into an isolated temporary staging directory so local
 *   dev vendor/ and .env remain completely untouched.
 * - Runs `composer install --no-dev --optimize-autoloader` inside staging.
 * - Excludes secrets, VCS, IDE/agent files, tests, frontend, caches, and logs.
 * - Preserves required empty storage/ and bootstrap/cache directories with .gitkeep.
 */

$projectRoot = dirname(__DIR__);
$deployDir = $projectRoot . DIRECTORY_SEPARATOR . 'deploy';
$outputZip = $deployDir . DIRECTORY_SEPARATOR . 'api.zip';

if (! class_exists(ZipArchive::class)) {
    fwrite(STDERR, "PHP ZipArchive extension is required to build deploy/api.zip.\n");
    exit(1);
}

$excludedTopLevel = [
    '.claude',
    '.codex',
    '.cursor',
    '.env',
    '.env.backup',
    '.env.production',
    '.git',
    '.idea',
    '.mcp.json',
    '.nova',
    '.phpunit.cache',
    '.phpunit.result.cache',
    '.vscode',
    '.zed',
    'AGENTS.md',
    'CLAUDE.md',
    'boost.json',
    'deploy',
    'frontend',
    'node_modules',
    'phpunit.xml',
    'pint.json',
    'scripts',
    'tests',
    'vendor',
];

$excludedRelativePrefixes = [
    'storage/app/firebase-',
    'storage/app/private/firebase-',
    'storage/logs/',
    'storage/framework/cache/',
    'storage/framework/sessions/',
    'storage/framework/views/',
    'storage/pail/',
    'bootstrap/cache/',
    'database/seeders/data/patients.csv',
    'database/seeders/data/patients.sample.csv',
];

$requiredWritableDirs = [
    'bootstrap/cache',
    'storage/app/private',
    'storage/app/public',
    'storage/framework/cache/data',
    'storage/framework/sessions',
    'storage/framework/testing',
    'storage/framework/views',
    'storage/logs',
];

$stagingDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pedi-api-deploy-' . bin2hex(random_bytes(6));

function deleteDirectory(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        /** @var SplFileInfo $item */
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

function shouldExclude(string $relativePosix, array $excludedTopLevel, array $excludedRelativePrefixes): bool
{
    $firstSegment = explode('/', $relativePosix, 2)[0];
    if (in_array($firstSegment, $excludedTopLevel, true)) {
        return true;
    }

    foreach ($excludedRelativePrefixes as $prefix) {
        if ($relativePosix === rtrim($prefix, '/') || str_starts_with($relativePosix, $prefix)) {
            return true;
        }
    }

    if (str_ends_with($relativePosix, '.log')) {
        return true;
    }

    return false;
}

try {
    if (! mkdir($stagingDir, 0755, true) && ! is_dir($stagingDir)) {
        throw new RuntimeException("Failed to create staging directory: {$stagingDir}");
    }

    fwrite(STDOUT, "Staging backend files into {$stagingDir}...\n");

    $dirIterator = new RecursiveDirectoryIterator($projectRoot, FilesystemIterator::SKIP_DOTS);
    $filterIterator = new RecursiveCallbackFilterIterator(
        $dirIterator,
        function (SplFileInfo $current) use ($projectRoot, $excludedTopLevel, $excludedRelativePrefixes): bool {
            $relPath = substr($current->getPathname(), strlen($projectRoot) + 1);
            $relPosix = str_replace('\\', '/', $relPath);

            return ! shouldExclude($relPosix, $excludedTopLevel, $excludedRelativePrefixes);
        }
    );

    $iterator = new RecursiveIteratorIterator($filterIterator, RecursiveIteratorIterator::SELF_FIRST);

    foreach ($iterator as $item) {
        /** @var SplFileInfo $item */
        $relPath = substr($item->getPathname(), strlen($projectRoot) + 1);
        $targetPath = $stagingDir . DIRECTORY_SEPARATOR . $relPath;

        if ($item->isDir()) {
            if (! is_dir($targetPath) && ! mkdir($targetPath, 0755, true) && ! is_dir($targetPath)) {
                throw new RuntimeException("Failed to create directory: {$targetPath}");
            }
        } else {
            $parentDir = dirname($targetPath);
            if (! is_dir($parentDir)) {
                mkdir($parentDir, 0755, true);
            }
            if (! copy($item->getPathname(), $targetPath)) {
                throw new RuntimeException("Failed to copy file: {$relPath}");
            }
        }
    }

    // Ensure writable storage & bootstrap/cache directories exist with .gitkeep
    foreach ($requiredWritableDirs as $relDir) {
        $fullDir = $stagingDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
        if (! is_dir($fullDir)) {
            mkdir($fullDir, 0755, true);
        }
        $gitkeep = $fullDir . DIRECTORY_SEPARATOR . '.gitkeep';
        if (! file_exists($gitkeep)) {
            file_put_contents($gitkeep, '');
        }
    }

    // Install production-only Composer dependencies inside staging
    fwrite(STDOUT, "Running composer install --no-dev --optimize-autoloader in staging...\n");
    $composerCmd = sprintf(
        'composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --working-dir=%s',
        escapeshellarg($stagingDir)
    );
    passthru($composerCmd, $exitCode);
    if ($exitCode !== 0) {
        throw new RuntimeException("composer install failed with exit code {$exitCode}.");
    }

    // Remove any cached PHP files that might have been generated in bootstrap/cache
    $bootstrapCache = $stagingDir . DIRECTORY_SEPARATOR . 'bootstrap' . DIRECTORY_SEPARATOR . 'cache';
    foreach (glob($bootstrapCache . DIRECTORY_SEPARATOR . '*.php') ?: [] as $cachedPhp) {
        @unlink($cachedPhp);
    }

    // Create deploy/api.zip with POSIX paths
    if (! is_dir($deployDir)) {
        mkdir($deployDir, 0755, true);
    }
    if (file_exists($outputZip)) {
        unlink($outputZip);
    }

    $zip = new ZipArchive();
    if ($zip->open($outputZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("Unable to open zip archive for writing: {$outputZip}");
    }

    $fileCount = 0;
    $stagingIterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stagingDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($stagingIterator as $item) {
        /** @var SplFileInfo $item */
        $relPath = substr($item->getPathname(), strlen($stagingDir) + 1);
        $relPosix = str_replace('\\', '/', $relPath);

        if ($item->isDir()) {
            $zip->addEmptyDir($relPosix);
        } else {
            $zip->addFile($item->getPathname(), $relPosix);
            $fileCount++;
        }
    }

    $zip->close();

    $sizeMb = number_format(filesize($outputZip) / (1024 * 1024), 2);
    fwrite(STDOUT, "Created deploy/api.zip ({$fileCount} files, {$sizeMb} MB)\n");
} finally {
    deleteDirectory($stagingDir);
}
