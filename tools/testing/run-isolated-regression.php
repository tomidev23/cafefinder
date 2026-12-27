<?php

declare(strict_types=1);

use CafeFinder\Testing\RegressionIsolationPolicy;

require __DIR__.'/RegressionIsolationPolicy.php';

$repositoryRoot = dirname(__DIR__, 2);
$arguments = $argv;
array_shift($arguments);
$engine = null;
$mariaDbRoot = null;
$nativeWorkerPath = null;
$phpunitArguments = [];
$readingPhpunitArguments = false;

while ($arguments !== []) {
    $argument = array_shift($arguments);

    if ($readingPhpunitArguments) {
        $phpunitArguments[] = $argument;

        continue;
    }

    if ($argument === '--') {
        $readingPhpunitArguments = true;

        continue;
    }

    if ($argument === '--engine' && $arguments !== []) {
        $engine = array_shift($arguments);

        continue;
    }

    if ($argument === '--mariadb-root' && $arguments !== []) {
        $mariaDbRoot = array_shift($arguments);

        continue;
    }

    if ($argument === '--native-worker' && $arguments !== []) {
        $nativeWorkerPath = array_shift($arguments);

        continue;
    }

    if (in_array($argument, ['--configuration', '-c', '--no-configuration', '--bootstrap', '--cache-directory'], true)) {
        fwrite(STDERR, "The runner controls PHPUnit configuration, bootstrap, and cache paths.\n");
        exit(2);
    }

    fwrite(STDERR, "Unsupported runner option. Use --engine sqlite|mariadb [--mariadb-root PATH] -- [PHPUnit arguments].\n");
    exit(2);
}

if (! in_array($engine, ['sqlite', 'mariadb'], true)) {
    fwrite(STDERR, "A disposable database engine is required: --engine sqlite|mariadb.\n");
    exit(2);
}

$bubblewrap = '/usr/bin/bwrap';

if (! is_executable($bubblewrap)) {
    fwrite(STDERR, "Required Bubblewrap isolation is unavailable; no unsandboxed fallback is permitted.\n");
    exit(2);
}

$runRoot = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).'/cafefinder-regression-'.getmypid().'-'.bin2hex(random_bytes(6));

if (! mkdir($runRoot, 0700) || is_link($runRoot)) {
    fwrite(STDERR, "Could not create a private run directory.\n");
    exit(2);
}

foreach (['bootstrap', 'db', 'home', 'phpunit-cache', 'storage/app/private', 'storage/app/public', 'storage/app/media', 'storage/app/private/media-staging', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'tmp', 'xdg-cache'] as $directory) {
    if (! mkdir($runRoot.'/'.$directory, 0700, true)) {
        fwrite(STDERR, "Could not create an isolated run subdirectory.\n");
        exit(2);
    }
}

$configuration = [
    'APP_ENV' => 'testing',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'APP_URL' => 'http://127.0.0.1:18080',
    'APP_DEBUG' => 'true',
    'APP_MAINTENANCE_DRIVER' => 'file',
    'APP_CONFIG_CACHE' => $runRoot.'/bootstrap/config.php',
    'APP_SERVICES_CACHE' => $runRoot.'/bootstrap/services.php',
    'APP_PACKAGES_CACHE' => $runRoot.'/bootstrap/packages.php',
    'APP_ROUTES_CACHE' => $runRoot.'/bootstrap/routes.php',
    'APP_EVENTS_CACHE' => $runRoot.'/bootstrap/events.php',
    'LARAVEL_STORAGE_PATH' => $runRoot.'/storage',
    'VIEW_COMPILED_PATH' => $runRoot.'/storage/framework/views',
    'MEDIA_STORAGE_PATH' => $runRoot.'/storage/app/media',
    'MEDIA_STAGING_PATH' => $runRoot.'/storage/app/private/media-staging',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array',
    'LOG_CHANNEL' => 'single',
    'FILESYSTEM_DISK' => 'local',
    'BROADCAST_CONNECTION' => 'null',
    'DB_URL' => '',
    'DATABASE_URL' => '',
    'DB_CONNECTION' => $engine === 'sqlite' ? 'sqlite' : 'mariadb',
    'DB_DATABASE' => $engine === 'sqlite' ? $runRoot.'/db/testing.sqlite' : (getenv('CAFE_TEST_MARIADB_SCHEMA') ?: ''),
    'DB_HOST' => $engine === 'mariadb' ? 'localhost' : '127.0.0.1',
    'DB_PORT' => '3306',
    'DB_SOCKET' => $engine === 'mariadb' ? (getenv('CAFE_TEST_MARIADB_SOCKET') ?: '') : '',
    'DB_USERNAME' => $engine === 'mariadb' ? (getenv('CAFE_TEST_MARIADB_USER') ?: '') : '',
    'DB_PASSWORD' => $engine === 'mariadb' ? (getenv('CAFE_TEST_MARIADB_PASSWORD') ?: '') : '',
    'TMPDIR' => $runRoot.'/tmp',
    'HOME' => $runRoot.'/home',
    'XDG_CACHE_HOME' => $runRoot.'/xdg-cache',
    'PATH' => '/usr/bin:/bin',
    'LANG' => 'C.UTF-8',
    'TZ' => 'UTC',
    'BCRYPT_ROUNDS' => '4',
    'PULSE_ENABLED' => 'false',
    'TELESCOPE_ENABLED' => 'false',
    'NIGHTWATCH_ENABLED' => 'false',
];

if ($nativeWorkerPath !== null) {
    $nativeWorker = realpath($nativeWorkerPath);
    $expectedHash = 'd78c250827b83659f5944a32ae0051031a96395297825ef9e52a986e4ceeb2e2';

    if ($nativeWorker === false || is_link($nativeWorkerPath) || ! is_file($nativeWorker) || ! is_executable($nativeWorker) || hash_file('sha256', $nativeWorker) !== $expectedHash) {
        fwrite(STDERR, "Native integration requires the approved pinned ZXing-C++ worker.\n");
        exit(2);
    }

    $sandboxWorker = $runRoot.'/native-worker';

    if (! copy($nativeWorker, $sandboxWorker) || ! chmod($sandboxWorker, 0500)) {
        fwrite(STDERR, "Could not stage the approved worker in the disposable run directory.\n");
        exit(2);
    }

    $faultWorker = $runRoot.'/fault-worker';
    $compiler = proc_open(['/usr/bin/g++', '-std=c++17', '-O2', '-static', '-Wall', '-Wextra', '-Werror', $repositoryRoot.'/tests/Fixtures/qris-decoder-fault-worker.cpp', '-o', $faultWorker], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $compilerPipes);

    if (! is_resource($compiler) || proc_close($compiler) !== 0 || ! is_file($faultWorker)) {
        fwrite(STDERR, "Could not build the disposable native fault-injection fixture.\n");
        exit(2);
    }

    chmod($faultWorker, 0500);
    $configuration['MERCHANT_QRIS_DECODER_ENABLED'] = 'true';
    $configuration['MERCHANT_QRIS_DECODER_WORKER_PATH'] = $sandboxWorker;
    $configuration['QRIS_NATIVE_TEST_REQUIRED'] = '1';
    $configuration['QRIS_TEST_FAULT_WORKER_PATH'] = $faultWorker;
}

try {
    $summary = RegressionIsolationPolicy::validate($configuration, $repositoryRoot, $runRoot, $engine, $mariaDbRoot);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Isolation preflight rejected the run: '.$exception->getMessage()."\n");
    fwrite(STDERR, "No Laravel bootstrap or PHPUnit process was started. Run directory: {$runRoot}\n");
    exit(2);
}

$summary['host_net_namespace'] = readlink('/proc/self/ns/net') ?: '';
$summary['host_mount_namespace'] = readlink('/proc/self/ns/mnt') ?: '';

$hostMariaDbSocket = null;
if ($engine === 'mariadb') {
    $hostMariaDbSocket = $summary['socket'];
    $sandboxMariaDbSocket = $runRoot.'/db/mariadb.sock';

    if (! touch($sandboxMariaDbSocket)) {
        fwrite(STDERR, "Could not create the private sandbox socket mount point.\n");
        exit(2);
    }

    chmod($sandboxMariaDbSocket, 0600);
    $configuration['DB_SOCKET'] = $sandboxMariaDbSocket;
    $summary['socket'] = $sandboxMariaDbSocket;
    $summary['host_socket'] = $hostMariaDbSocket;
}

if ($engine === 'sqlite' && ! touch($configuration['DB_DATABASE'])) {
    fwrite(STDERR, "Could not create the disposable SQLite database file.\n");
    exit(2);
}

$bwrapArguments = [
    $bubblewrap,
    '--tmpfs', '/',
    '--dir', '/usr',
    '--ro-bind', '/usr', '/usr',
    '--dir', '/etc',
    '--ro-bind', '/etc', '/etc',
    '--dir', '/home',
    '--dir', dirname(dirname($repositoryRoot)),
    '--dir', dirname($repositoryRoot),
    '--ro-bind', $repositoryRoot, $repositoryRoot,
    '--dir', '/tmp',
    '--tmpfs', '/tmp',
    '--dir', '/run',
    '--tmpfs', '/run',
    '--dir', $runRoot,
    '--bind', $runRoot, $runRoot,
    '--proc', '/proc',
    '--dev', '/dev',
    '--symlink', 'usr/bin', '/bin',
    '--symlink', 'usr/lib', '/lib',
    '--symlink', readlink('/lib64') ?: 'usr/lib64', '/lib64',
    '--unshare-user',
    '--unshare-net',
    '--unshare-pid',
    '--unshare-uts',
    '--unshare-ipc',
    '--die-with-parent',
    '--new-session',
    '--clearenv',
];

foreach (glob($repositoryRoot.'/.env*') ?: [] as $environmentFile) {
    if (is_link($environmentFile) || ! is_file($environmentFile)) {
        fwrite(STDERR, "A repository environment path is a symlink or non-file; refusing bootstrap.\n");
        exit(2);
    }

    $bwrapArguments = [...$bwrapArguments, '--ro-bind', '/dev/null', $environmentFile];
}

if ($engine === 'mariadb') {
    $bwrapArguments = [...$bwrapArguments, '--ro-bind', (string) $hostMariaDbSocket, $configuration['DB_SOCKET']];
}

$sharedPathSnapshot = snapshotSharedApplicationPaths($repositoryRoot);
$launchPath = $runRoot.'/launch.json';
$launchConfiguration = [
    'environment' => $configuration,
    'engine' => $engine,
    'summary' => $summary,
    'repository_root' => $repositoryRoot,
    'run_root' => $runRoot,
    'phpunit_arguments' => $phpunitArguments,
];

if (file_put_contents($launchPath, json_encode($launchConfiguration, JSON_THROW_ON_ERROR), LOCK_EX) === false || ! chmod($launchPath, 0600)) {
    fwrite(STDERR, "Could not create private launch configuration.\n");
    exit(2);
}

$bwrapArguments = [...$bwrapArguments, '--chdir', $repositoryRoot, '/usr/bin/php', 'tools/testing/sandbox-launch.php', $launchPath];

fwrite(STDOUT, 'Disposable run: '.$runRoot."\n");
fwrite(STDOUT, 'Engine: '.$engine."; isolated Laravel bootstrap will verify effective paths before PHPUnit. MariaDB credentials are not displayed.\n");

$process = proc_open($bwrapArguments, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);

if (! is_resource($process)) {
    fwrite(STDERR, "Could not start the isolated PHPUnit process.\n");
    exit(2);
}

$testStatus = (int) proc_close($process);
$sharedPathAfter = snapshotSharedApplicationPaths($repositoryRoot);
$sharedPathChanges = count(array_diff_assoc($sharedPathAfter, $sharedPathSnapshot))
    + count(array_diff_assoc($sharedPathSnapshot, $sharedPathAfter));

if ($sharedPathChanges === 0) {
    fwrite(STDOUT, "Shared application storage metadata is unchanged across the run (metadata comparison only).\n");
} else {
    fwrite(STDERR, "Shared application storage metadata changed during the run; unrelated concurrent activity cannot be excluded. No contents were inspected.\n");
}

fwrite(STDOUT, "Disposable artifacts retained under {$runRoot}; no automatic cleanup was performed.\n");
exit($testStatus);

/** @return array<string, string> */
function snapshotSharedApplicationPaths(string $repositoryRoot): array
{
    $snapshot = [];

    foreach (['storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/app/private', 'storage/app/public', 'storage/logs', 'bootstrap/cache'] as $relativePath) {
        $root = $repositoryRoot.'/'.$relativePath;

        if (! file_exists($root) && ! is_link($root)) {
            $snapshot[$relativePath] = 'absent';

            continue;
        }

        $paths = [$root];
        $metadata = @lstat($root);
        $snapshot[$relativePath] = $metadata === false ? 'unavailable' : implode(':', [$metadata['mode'], $metadata['size'], $metadata['mtime'], $metadata['ctime'], $metadata['ino']]);

        if (is_dir($root) && ! is_link($root)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($iterator as $entry) {
                $paths[] = $entry->getPathname();
            }
        }

        foreach ($paths as $path) {
            if ($path === $root) {
                continue;
            }

            $metadata = @lstat($path);
            $relative = substr($path, strlen($repositoryRoot) + 1);
            $snapshot[$relative] = $metadata === false ? 'unavailable' : implode(':', [$metadata['mode'], $metadata['size'], $metadata['mtime'], $metadata['ctime'], $metadata['ino']]);
        }
    }

    ksort($snapshot);

    return $snapshot;
}
