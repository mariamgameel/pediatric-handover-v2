<?php

declare(strict_types=1);

/**
 * Packages the single-domain Hostinger deployment:
 *   deploy/laravel.zip                -> Laravel app for sibling ../laravel/ folder
 *   deploy/public_html.zip            -> React build (same-origin /api/v1) + .htaccess + api.php
 *   deploy/laravel.env.checklist.txt  -> Server .env checklist (kept outside both zips)
 *
 * Deletes any old deploy/ and frontend/deploy/ folders first.
 */

$projectRoot = dirname(__DIR__);
$frontendDir = $projectRoot . DIRECTORY_SEPARATOR . 'frontend';
$deployDir = $projectRoot . DIRECTORY_SEPARATOR . 'deploy';
$frontendDeployDir = $frontendDir . DIRECTORY_SEPARATOR . 'deploy';
$laravelZipPath = $deployDir . DIRECTORY_SEPARATOR . 'laravel.zip';
$publicHtmlZipPath = $deployDir . DIRECTORY_SEPARATOR . 'public_html.zip';
$checklistPath = $deployDir . DIRECTORY_SEPARATOR . 'laravel.env.checklist.txt';
$apiEntryTemplate = $projectRoot . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'api.php';

if (! class_exists(ZipArchive::class)) {
    fwrite(STDERR, "PHP ZipArchive extension is required.\n");
    exit(1);
}

if (! file_exists($apiEntryTemplate)) {
    fwrite(STDERR, "Missing entry point template: scripts/api.php\n");
    exit(1);
}

function deleteDirRecursive(string $dir): void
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

function zipDirectory(string $sourceDir, string $outputZip): int
{
    $zip = new ZipArchive();
    if ($zip->open($outputZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("Unable to open zip archive: {$outputZip}");
    }

    $fileCount = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item) {
        /** @var SplFileInfo $item */
        $relPath = substr($item->getPathname(), strlen($sourceDir) + 1);
        $relPosix = str_replace('\\', '/', $relPath);

        if ($item->isDir()) {
            $zip->addEmptyDir($relPosix);
        } else {
            $zip->addFile($item->getPathname(), $relPosix);
            $fileCount++;
        }
    }

    $zip->close();

    return $fileCount;
}

// 1. Clean old deploy directories
fwrite(STDOUT, "Cleaning old deploy/ and frontend/deploy/ folders...\n");
deleteDirRecursive($deployDir);
deleteDirRecursive($frontendDeployDir);
if (! mkdir($deployDir, 0755, true) && ! is_dir($deployDir)) {
    throw new RuntimeException("Unable to create deploy directory: {$deployDir}");
}

// 2. Build frontend in same-origin production mode
fwrite(STDOUT, "Building frontend in same-origin mode (VITE_SAME_ORIGIN=true, VITE_API_BASE_URL=/api/v1)...\n");
$prevSameOrigin = getenv('VITE_SAME_ORIGIN');
$prevApiBase = getenv('VITE_API_BASE_URL');
$prevTz = getenv('VITE_HOSPITAL_TIMEZONE');

putenv('VITE_SAME_ORIGIN=true');
putenv('VITE_API_BASE_URL=/api/v1');
putenv('VITE_HOSPITAL_TIMEZONE=Africa/Cairo');

$originalCwd = getcwd();
chdir($frontendDir);
passthru('npm run build', $frontendExit);
if ($originalCwd !== false) {
    chdir($originalCwd);
}

// Restore environment
putenv($prevSameOrigin === false ? 'VITE_SAME_ORIGIN' : "VITE_SAME_ORIGIN={$prevSameOrigin}");
putenv($prevApiBase === false ? 'VITE_API_BASE_URL' : "VITE_API_BASE_URL={$prevApiBase}");
putenv($prevTz === false ? 'VITE_HOSPITAL_TIMEZONE' : "VITE_HOSPITAL_TIMEZONE={$prevTz}");

if ($frontendExit !== 0) {
    fwrite(STDERR, "Frontend production build failed with exit code {$frontendExit}.\n");
    exit($frontendExit);
}

$distDir = $frontendDir . DIRECTORY_SEPARATOR . 'dist';
if (! is_dir($distDir) || ! file_exists($distDir . DIRECTORY_SEPARATOR . '.htaccess')) {
    fwrite(STDERR, "Frontend dist/ or dist/.htaccess missing after build.\n");
    exit(1);
}

// 3. Stage & zip public_html.zip (dist/* + api.php)
$publicStaging = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pedi-public-html-' . bin2hex(random_bytes(6));
$laravelStaging = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pedi-laravel-single-' . bin2hex(random_bytes(6));

try {
    mkdir($publicStaging, 0755, true);

    $distIterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($distDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($distIterator as $item) {
        /** @var SplFileInfo $item */
        $relPath = substr($item->getPathname(), strlen($distDir) + 1);
        $target = $publicStaging . DIRECTORY_SEPARATOR . $relPath;
        if ($item->isDir()) {
            if (! is_dir($target)) {
                mkdir($target, 0755, true);
            }
        } else {
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0755, true);
            }
            copy($item->getPathname(), $target);
        }
    }

    // Add Laravel public_html entry point as api.php
    copy($apiEntryTemplate, $publicStaging . DIRECTORY_SEPARATOR . 'api.php');

    $publicFileCount = zipDirectory($publicStaging, $publicHtmlZipPath);
    $publicSizeKb = number_format(filesize($publicHtmlZipPath) / 1024, 1);
    $publicSha256 = hash_file('sha256', $publicHtmlZipPath);
    fwrite(STDOUT, "Created deploy/public_html.zip ({$publicFileCount} files, {$publicSizeKb} kB, SHA-256: {$publicSha256})\n");

    // 4. Stage & zip laravel.zip (Laravel app without public/, root .htaccess, dev/secret/agent files)
    $excludedTopLevel = [
        '.claude',
        '.codex',
        '.cursor',
        '.env',
        '.env.backup',
        '.env.production',
        '.git',
        '.htaccess',
        '.idea',
        '.mcp.json',
        '.nova',
        '.phpunit.cache',
        '.phpunit.result.cache',
        '.vscode',
        '.zed',
        'AGENTS.md',
        'CLAUDE.md',
        'DEPLOY.md',
        'boost.json',
        'deploy',
        'frontend',
        'node_modules',
        'phpunit.xml',
        'pint.json',
        'public',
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

    mkdir($laravelStaging, 0755, true);
    fwrite(STDOUT, "Staging Laravel backend into {$laravelStaging}...\n");

    $dirIterator = new RecursiveDirectoryIterator($projectRoot, FilesystemIterator::SKIP_DOTS);
    $filterIterator = new RecursiveCallbackFilterIterator(
        $dirIterator,
        function (SplFileInfo $current) use ($projectRoot, $excludedTopLevel, $excludedRelativePrefixes): bool {
            $relPath = substr($current->getPathname(), strlen($projectRoot) + 1);
            $relPosix = str_replace('\\', '/', $relPath);
            $firstSegment = explode('/', $relPosix, 2)[0];

            if (in_array($firstSegment, $excludedTopLevel, true)) {
                return false;
            }

            foreach ($excludedRelativePrefixes as $prefix) {
                if ($relPosix === rtrim($prefix, '/') || str_starts_with($relPosix, $prefix)) {
                    return false;
                }
            }

            if (str_ends_with($relPosix, '.log')) {
                return false;
            }

            return true;
        }
    );

    $laravelIterator = new RecursiveIteratorIterator($filterIterator, RecursiveIteratorIterator::SELF_FIRST);
    foreach ($laravelIterator as $item) {
        /** @var SplFileInfo $item */
        $relPath = substr($item->getPathname(), strlen($projectRoot) + 1);
        $target = $laravelStaging . DIRECTORY_SEPARATOR . $relPath;
        if ($item->isDir()) {
            if (! is_dir($target)) {
                mkdir($target, 0755, true);
            }
        } else {
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0755, true);
            }
            copy($item->getPathname(), $target);
        }
    }

    foreach ($requiredWritableDirs as $relDir) {
        $fullDir = $laravelStaging . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
        if (! is_dir($fullDir)) {
            mkdir($fullDir, 0755, true);
        }
        $gitkeep = $fullDir . DIRECTORY_SEPARATOR . '.gitkeep';
        if (! file_exists($gitkeep)) {
            file_put_contents($gitkeep, '');
        }
    }

    fwrite(STDOUT, "Running composer install --no-dev --optimize-autoloader in staging...\n");
    $composerCmd = sprintf(
        'composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --working-dir=%s',
        escapeshellarg($laravelStaging)
    );
    passthru($composerCmd, $composerExit);
    if ($composerExit !== 0) {
        throw new RuntimeException("composer install failed with exit code {$composerExit}.");
    }

    $bootstrapCache = $laravelStaging . DIRECTORY_SEPARATOR . 'bootstrap' . DIRECTORY_SEPARATOR . 'cache';
    foreach (glob($bootstrapCache . DIRECTORY_SEPARATOR . '*.php') ?: [] as $cachedPhp) {
        @unlink($cachedPhp);
    }

    $laravelFileCount = zipDirectory($laravelStaging, $laravelZipPath);
    $laravelSizeMb = number_format(filesize($laravelZipPath) / (1024 * 1024), 2);
    $laravelSha256 = hash_file('sha256', $laravelZipPath);
    fwrite(STDOUT, "Created deploy/laravel.zip ({$laravelFileCount} files, {$laravelSizeMb} MB, SHA-256: {$laravelSha256})\n");

    // 5. Generate deploy/laravel.env.checklist.txt (NOT inside either zip)
    $checklist = <<<'TXT'
Pediatric Handover System — Server .env Checklist (Single-Domain Hostinger)
===========================================================================
Target site: https://brave-azure-porcupine-93.hostingersite.com
Location on server: ../laravel/.env  (sibling of public_html/, NOT web-accessible)

Copy `laravel/.env.production.example` to `laravel/.env`, set `chmod 600 .env`,
and fill in the values below (NEVER commit real secrets to git).

1. Application (copy verbatim)
------------------------------
APP_NAME="Pediatric Handover System"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_TIMEZONE=UTC
APP_URL=https://brave-azure-porcupine-93.hostingersite.com

2. Security, CORS, Sessions, Cache & Queue (copy verbatim)
----------------------------------------------------------
BCRYPT_ROUNDS=12
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning
SESSION_DRIVER=array
CACHE_STORE=database
QUEUE_CONNECTION=sync
HOSPITAL_TIMEZONE="Africa/Cairo"
SANCTUM_EXPIRATION=1440
API_DOCS_ENABLED=false
API_DOCS_PERSIST_AUTH=false
CORS_ALLOWED_ORIGINS=https://brave-azure-porcupine-93.hostingersite.com

3. MySQL Database (fill from hPanel -> Databases)
-------------------------------------------------
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=<YOUR_HOSTINGER_DB_NAME>
DB_USERNAME=<YOUR_HOSTINGER_DB_USER>
DB_PASSWORD=<YOUR_HOSTINGER_DB_PASSWORD>
DB_TIMEZONE="+00:00"

4. SMTP Mail (REQUIRED for 6-digit password reset emails)
---------------------------------------------------------
# Do NOT leave MAIL_MAILER=log or reset codes will never reach users.
MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=<YOUR_SMTP_HOST_EG_smtp.hostinger.com>
MAIL_PORT=465
MAIL_USERNAME=<YOUR_SMTP_EMAIL_OR_USERNAME>
MAIL_PASSWORD=<YOUR_SMTP_PASSWORD>
MAIL_FROM_ADDRESS="<YOUR_FROM_EMAIL>"
MAIL_FROM_NAME="${APP_NAME}"

5. Admin & Optional Google OAuth (placeholders)
-----------------------------------------------
# Create the first production admin interactively via: php artisan admin:create
# If AdminSeeder is ever run in production, ADMIN_PASSWORD must be >= 12 chars & non-default.
ADMIN_DOCTOR_ID=DOC-ADMIN-01
ADMIN_NAME="Hospital Admin"
ADMIN_EMAIL=<YOUR_ADMIN_EMAIL>
ADMIN_PASSWORD=<LEAVE_EMPTY_OR_12+_CHAR_STRONG_PASSWORD>
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_IDS=

# Firebase Cloud Messaging (FCM HTTP v1) push notifications
# Upload your Firebase Service Account JSON to laravel/storage/app/private/firebase-service-account.json
FIREBASE_PUSH_ENABLED=false
FIREBASE_PROJECT_ID=
FIREBASE_CREDENTIALS=storage/app/private/firebase-service-account.json

6. Required Artisan Commands After Saving .env (inside laravel/)
----------------------------------------------------------------
php artisan key:generate --force
php artisan migrate --force
php artisan admin:create
php artisan config:cache
php artisan route:cache
chmod -R 775 storage bootstrap/cache

WARNING: This is a temporary Hostinger domain — use ONLY fake test data!
TXT;

    file_put_contents($checklistPath, $checklist . "\n");
    fwrite(STDOUT, "Created deploy/laravel.env.checklist.txt\n");
} finally {
    deleteDirRecursive($publicStaging);
    deleteDirRecursive($laravelStaging);
}
