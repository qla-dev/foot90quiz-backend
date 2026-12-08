<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| redeploy.php — one-hit deploy endpoint (shared-hosting friendly)
|--------------------------------------------------------------------------
| Hit https://foot90quiz.app/backend/redeploy.php to:
|   git pull --ff-only  →  composer install  →  migrate --force  →  cache rebuild
| Mirrors the pattern used by the other qla.dev Laravel backends
| (gta-backend, mahala-backend, hideya-backend, ...).
|
| NOTE: this endpoint is unauthenticated, matching the sibling projects.
| If you want it gated, add a shared-secret check (e.g. ?token=...) here.
*/

set_time_limit(0);
ini_set('memory_limit', '512M');
ini_set('output_buffering', '0');
ini_set('zlib.output_compression', '0');

$baseDir = dirname(__DIR__);
chdir($baseDir);
putenv('COMPOSER_ALLOW_SUPERUSER=1');
putenv('COMPOSER_NO_INTERACTION=1');

// Guard against a DB_HOST accidentally saved with an http(s):// prefix.
$environmentFile = $baseDir.DIRECTORY_SEPARATOR.'.env';
if (is_file($environmentFile)) {
    $environment = file_get_contents($environmentFile);

    if (is_string($environment)) {
        $normalizedEnvironment = preg_replace('/^(DB_HOST=)https?:\/\//m', '$1', $environment);

        if (is_string($normalizedEnvironment) && $normalizedEnvironment !== $environment) {
            file_put_contents($environmentFile, $normalizedEnvironment, LOCK_EX);
        }
    }
}

$composerHome = $baseDir.DIRECTORY_SEPARATOR.'.composer';
$composerCache = $composerHome.DIRECTORY_SEPARATOR.'cache';

foreach ([$composerHome, $composerCache] as $directory) {
    if (! is_dir($directory)) {
        mkdir($directory, 0755, true);
    }
}

putenv('HOME='.$composerHome);
putenv('COMPOSER_HOME='.$composerHome);
putenv('COMPOSER_CACHE_DIR='.$composerCache);
putenv('COMPOSER_MEMORY_LIMIT=512M');

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
}

while (ob_get_level() > 0) {
    ob_end_flush();
}
ob_implicit_flush(true);

$startedAt = time();
$write = static function (string $message): void {
    echo $message;
    flush();
};
$shellArg = static fn (string $value): string => escapeshellarg($value);

$findExecutable = static function (array $commands): ?string {
    foreach ($commands as $command) {
        if (str_contains($command, DIRECTORY_SEPARATOR) && is_file($command) && is_executable($command)) {
            return $command;
        }

        $check = PHP_OS_FAMILY === 'Windows'
            ? 'where '.escapeshellarg($command)
            : 'command -v '.escapeshellarg($command);
        $output = [];
        exec($check, $output, $exitCode);
        if ($exitCode === 0 && isset($output[0]) && $output[0] !== '') {
            return trim($output[0]);
        }
    }

    return null;
};

$downloadComposer = static function (string $targetFile, callable $write): bool {
    $composerUrl = 'https://getcomposer.org/download/latest-stable/composer.phar';
    $write("Composer was not found. Downloading local composer.phar...\n");

    $composerPhar = @file_get_contents($composerUrl);

    if ($composerPhar === false) {
        $write("Could not download Composer from {$composerUrl}.\n");
        $write("Ensure allow_url_fopen is enabled, or upload composer.phar to the project root.\n");

        return false;
    }

    if (@file_put_contents($targetFile, $composerPhar) === false) {
        $write("Could not write Composer to {$targetFile}. Check directory permissions.\n");

        return false;
    }

    $write("Saved local Composer to {$targetFile}.\n");

    return true;
};

$php = $findExecutable(array_filter([
    PHP_SAPI === 'cli' ? PHP_BINARY : null,
    'php',
    '/usr/local/bin/php',
    '/usr/bin/php',
    '/opt/cpanel/ea-php82/root/usr/bin/php',
    '/opt/cpanel/ea-php83/root/usr/bin/php',
    '/opt/cpanel/ea-php84/root/usr/bin/php',
]));

if ($php === null) {
    $write("Could not find CLI PHP.\n");
    exit(127);
}

$phpCommand = $shellArg($php);
$composerPhar = $baseDir.DIRECTORY_SEPARATOR.'composer.phar';
$composer = null;

if (is_file($composerPhar)) {
    // Validate the phar is not corrupt; re-download if it is.
    $testCmd = $phpCommand.' '.$shellArg($composerPhar).' --version 2>&1';
    exec($testCmd, $testOut, $testExit);
    if ($testExit !== 0) {
        $write("Existing composer.phar appears corrupt — removing and re-downloading.\n");
        @unlink($composerPhar);
        if ($downloadComposer($composerPhar, $write)) {
            $composer = $phpCommand.' '.$shellArg($composerPhar);
        }
    } else {
        $composer = $phpCommand.' '.$shellArg($composerPhar);
    }
} else {
    $globalComposer = $findExecutable(['composer']);

    if ($globalComposer !== null) {
        $composer = $shellArg($globalComposer);
    } elseif ($downloadComposer($composerPhar, $write)) {
        $composer = $phpCommand.' '.$shellArg($composerPhar);
    }
}

if ($composer === null) {
    exit(127);
}

$runCommand = static function (string $command, string $cwd, callable $write): int {
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, $cwd);

    if (! is_resource($process)) {
        $write("Failed to start command: {$command}\n");

        return 1;
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $lastOutputAt = time();
    $exitCode = null;

    do {
        foreach ([1, 2] as $pipeNumber) {
            while (($line = fgets($pipes[$pipeNumber])) !== false) {
                $lastOutputAt = time();
                $write($line);
            }
        }

        $status = proc_get_status($process);
        if (! $status['running']) {
            $exitCode = $status['exitcode'];
            break;
        }

        if (time() - $lastOutputAt >= 15) {
            $lastOutputAt = time();
            $write('... still running at '.date('H:i:s')."\n");
        }
        usleep(100000);
    } while (true);

    foreach ([1, 2] as $pipeNumber) {
        while (($line = fgets($pipes[$pipeNumber])) !== false) {
            $write($line);
        }
        fclose($pipes[$pipeNumber]);
    }

    $closeCode = proc_close($process);

    return is_int($exitCode) && $exitCode >= 0 ? $exitCode : $closeCode;
};

// Pull first so a committed composer.phar arrives before we need it.
$write("\n=== Pulling latest code ===\n");
$write("Command: git pull --ff-only\n");
$pullExit = $runCommand('git pull --ff-only', $baseDir, $write);
if ($pullExit !== 0) {
    $write("Pulling latest code failed with exit code {$pullExit}.\n");
    exit($pullExit);
}

// Re-detect Composer after pull (a committed composer.phar may have arrived).
if (! is_file($composerPhar) && str_contains((string) $composer, 'composer.phar')) {
    $globalComposer = $findExecutable(['composer']);
    if ($globalComposer !== null) {
        $composer = $shellArg($globalComposer);
    } elseif ($downloadComposer($composerPhar, $write)) {
        $composer = $phpCommand.' '.$shellArg($composerPhar);
    }
}

$commands = [
    ['label' => 'Installing Composer dependencies', 'command' => $composer.' install --no-interaction --prefer-dist --no-progress --optimize-autoloader --no-dev --no-ansi'],
    ['label' => 'Clearing Laravel config cache', 'command' => $phpCommand.' artisan config:clear --no-ansi'],
    ['label' => 'Running database migrations', 'command' => $phpCommand.' artisan migrate --force --no-ansi'],
    ['label' => 'Rebuilding Laravel route cache', 'command' => $phpCommand.' artisan route:cache --no-ansi'],
    ['label' => 'Clearing Laravel view cache', 'command' => $phpCommand.' artisan view:clear --no-ansi'],
    ['label' => 'Clearing Laravel application cache', 'command' => $phpCommand.' artisan cache:clear --no-ansi'],
    ['label' => 'Rebuilding Laravel config cache', 'command' => $phpCommand.' artisan config:cache --no-ansi'],
];

foreach ($commands as $step) {
    $write("\n=== {$step['label']} ===\n");
    $write("Command: {$step['command']}\n");
    $exitCode = $runCommand($step['command'], $baseDir, $write);
    if ($exitCode !== 0) {
        $write("{$step['label']} failed with exit code {$exitCode}.\n");
        exit($exitCode);
    }
}

if (function_exists('opcache_reset')) {
    opcache_reset();
    $write("OPcache cleared.\n");
}

$write("\nRedeploy completed successfully in ".(time() - $startedAt)."s.\n");
