<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| redeploy.php — one-hit deploy endpoint (shared-hosting friendly)
|--------------------------------------------------------------------------
| Hit https://foot90quiz.app/redeploy.php to:
|   git pull --ff-only  →  composer install  →  migrate --force  →  cache rebuild
| Mirrors the pattern used by the other qla.dev Laravel backends
| (gta-backend, mahala-backend, hideya-backend, ...).
|
| NOTE: this endpoint is unauthenticated, matching the sibling projects.
| If you want it gated, add a shared-secret check (e.g. ?token=...) here.
*/

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
}

$unavailableFunctions = array_filter(
    ['exec', 'proc_open', 'putenv'],
    static fn (string $function): bool => ! function_exists($function),
);

if ($unavailableFunctions !== []) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }

    echo 'Redeploy requires PHP functions unavailable in this environment: '
        .implode(', ', $unavailableFunctions).". Run the deploy from a shell with these functions enabled.\n";
    exit(1);
}

set_time_limit(0);
ini_set('memory_limit', '512M');
ini_set('output_buffering', '0');
ini_set('zlib.output_compression', '0');

$baseDir = dirname(__DIR__);
if (! chdir($baseDir)) {
    echo "Could not enter the backend directory.\n";
    exit(1);
}

$composerHome = $baseDir.DIRECTORY_SEPARATOR.'.composer';
$composerCache = $composerHome.DIRECTORY_SEPARATOR.'cache';
if (! is_dir($composerCache) && ! @mkdir($composerCache, 0755, true) && ! is_dir($composerCache)) {
    echo "Could not create the Composer cache directory.\n";
    exit(1);
}

$deployLock = @fopen($composerHome.DIRECTORY_SEPARATOR.'deploy.lock', 'c');
if ($deployLock === false || ! flock($deployLock, LOCK_EX | LOCK_NB)) {
    echo "Could not acquire the deploy lock. Check for a running deploy or a permissions issue.\n";
    exit(1);
}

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

putenv('COMPOSER_HOME='.$composerHome);
putenv('COMPOSER_CACHE_DIR='.$composerCache);
putenv('COMPOSER_MEMORY_LIMIT=512M');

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

    $temporaryFile = tempnam(dirname($targetFile), 'composer-');
    if ($temporaryFile === false) {
        $write("Could not create a temporary Composer download file.\n");

        return false;
    }

    if (@file_put_contents($temporaryFile, $composerPhar) !== strlen($composerPhar)
        || ! @rename($temporaryFile, $targetFile)) {
        @unlink($temporaryFile);
        $write("Could not write Composer to {$targetFile}. Check directory permissions.\n");

        return false;
    }

    $write("Saved local Composer to {$targetFile}.\n");

    return true;
};

$php = null;
foreach (array_filter([
    PHP_SAPI === 'cli' ? PHP_BINARY : null,
    'php',
    '/usr/local/bin/php',
    '/usr/bin/php',
    '/opt/cpanel/ea-php83/root/usr/bin/php',
    '/opt/cpanel/ea-php84/root/usr/bin/php',
    '/opt/cpanel/ea-php82/root/usr/bin/php',
]) as $candidate) {
    $executable = $findExecutable([$candidate]);
    if ($executable === null) {
        continue;
    }

    $check = 'exit(PHP_SAPI === \'cli\' && PHP_VERSION_ID >= 80200 && PHP_VERSION_ID < 90000 ? 0 : 1);';
    exec($shellArg($executable).' -r '.$shellArg($check).' 2>&1', $versionOutput, $versionExit);
    if ($versionExit === 0) {
        $php = $executable;
        break;
    }
}

if ($php === null) {
    $write("Could not find CLI PHP compatible with the application's PHP 8.2+ requirement.\n");
    exit(127);
}

$phpCommand = $shellArg($php);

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

$composerPhar = $baseDir.DIRECTORY_SEPARATOR.'composer.phar';
// Use the CLI working directory so host aliases do not affect PHP's script path.
$localComposer = $phpCommand.' '.$shellArg('composer.phar');
$composer = null;

if (is_file($composerPhar)) {
    exec($localComposer.' --version 2>&1', $composerOutput, $composerExit);
    if ($composerExit === 0) {
        $composer = $localComposer;
    } else {
        $write("The local composer.phar could not start. Looking for another Composer installation.\n");
    }
}

if ($composer === null) {
    $globalComposer = $findExecutable(['composer', '/opt/cpanel/composer/bin/composer']);
    if ($globalComposer !== null) {
        $composer = $shellArg($globalComposer);
    } else {
        $temporaryDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'foot90-composer-'.bin2hex(random_bytes(12));
        if (! mkdir($temporaryDirectory, 0700)) {
            $write("Could not create a private temporary directory for Composer.\n");
            exit(1);
        }

        $fallbackPhar = $temporaryDirectory.DIRECTORY_SEPARATOR.'composer.phar';
        register_shutdown_function(static function () use ($fallbackPhar, $temporaryDirectory): void {
            if (is_file($fallbackPhar)) {
                unlink($fallbackPhar);
            }
            rmdir($temporaryDirectory);
        });

        if ($downloadComposer($fallbackPhar, $write)) {
            $composer = $phpCommand.' '.$shellArg($fallbackPhar);
        }
    }
}

if ($composer === null) {
    exit(127);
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

foreach ($commands as $index => $step) {
    $write("\n=== {$step['label']} ===\n");
    $write("Command: {$step['command']}\n");
    $exitCode = $runCommand($step['command'], $baseDir, $write);
    if ($exitCode !== 0) {
        $write("{$step['label']} failed with exit code {$exitCode}.\n");
        if ($index === 0) {
            clearstatcache();
            $write('Composer archive availability after failure: checkout '
                .(is_readable($composerPhar) ? 'readable' : 'unavailable')
                .', fallback '.(isset($fallbackPhar) && is_readable($fallbackPhar) ? 'readable' : 'unavailable').".\n");
        }
        exit($exitCode);
    }
}

if (function_exists('opcache_reset')) {
    opcache_reset();
    $write("OPcache cleared.\n");
}

$write("\nRedeploy completed successfully in ".(time() - $startedAt)."s.\n");

// Compare visibility of the same working archive in the two locations.
if (isset($fallbackPhar) && is_readable($fallbackPhar)) {
    $probePath = $composerHome.DIRECTORY_SEPARATOR.'composer.phar';
    $probe = @fopen($probePath, 'x+b');
    if ($probe !== false) {
        try {
            $source = fopen($fallbackPhar, 'rb');
            $size = stream_copy_to_stream($source, $probe);
            fclose($source);
            fflush($probe);
            chmod($probePath, 0600);
            $initial = fstat($probe);
            $write("Archive probe: copied {$size} bytes, link count {$initial['nlink']}.\n");
            $directoryStat = stat($composerHome);

            for ($second = 0; $second <= 45; $second++) {
                clearstatcache(true);
                $current = fstat($probe);
                $exists = is_file($probePath);
                $readable = is_readable($probePath);
                $control = is_readable($fallbackPhar);
                if ($second === 0 || $second === 5 || $second % 15 === 0) {
                    $write(sprintf(
                        "Archive probe +%ds UTC %s: checkout exists=%s readable=%s, open file links=%d size=%d, temporary archive readable=%s.\n",
                        $second, gmdate('H:i:s'), $exists ? 'yes' : 'no', $readable ? 'yes' : 'no',
                        $current['nlink'], $current['size'], $control ? 'yes' : 'no',
                    ));
                }
                if (! $readable && ($second === 0 || $second === 5)) {
                    $pathInfo = @lstat($probePath);
                    $parent = @stat($composerHome);
                    $write('Archive probe: lstat '.($pathInfo === false ? 'failed' : 'succeeded')
                        .', parent inode '.($parent !== false && $parent['ino'] === $directoryStat['ino'] ? 'unchanged' : 'changed or missing').".\n");
                    foreach (glob('/proc/self/fd/*') ?: [] as $descriptor) {
                        $descriptorStat = @stat($descriptor);
                        if ($descriptorStat === false || $descriptorStat['dev'] !== $current['dev'] || $descriptorStat['ino'] !== $current['ino']) {
                            continue;
                        }

                        $target = @readlink($descriptor);
                        $write('Archive probe: open descriptor '.match (true) {
                            $target === false => 'target unavailable',
                            $target === $probePath => 'remains at original path',
                            str_ends_with($target, ' (deleted)') => 'reports a deleted path',
                            ! str_contains($target, '/') => 'reports '.json_encode($target, JSON_INVALID_UTF8_SUBSTITUTE),
                            default => 'reports a moved path under '.basename(dirname($target)),
                        }.".\n");
                        break;
                    }
                }
                if (! $control || (! $readable && $second >= 5)) {
                    break;
                }
                sleep(1);
            }
        } finally {
            clearstatcache(true, $probePath);
            $probeStat = @stat($probePath);
            $handleStat = fstat($probe);
            if ($probeStat !== false && $probeStat['ino'] === $handleStat['ino'] && $probeStat['dev'] === $handleStat['dev']) {
                unlink($probePath);
            }
            fclose($probe);
        }
    } else {
        $write("Archive probe could not create a new checkout archive without overwriting a file.\n");
    }
}
