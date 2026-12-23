<?php

declare(strict_types=1);

namespace CafeFinder\Testing;

use RuntimeException;

final class RegressionIsolationPolicy
{
    /**
     * @param  array<string, string>  $configuration
     * @return array<string, string>
     */
    public static function validate(
        array $configuration,
        string $repositoryRoot,
        string $runRoot,
        string $engine,
        ?string $mariaDbRoot = null,
    ): array {
        $repository = self::canonicalDirectory($repositoryRoot, 'repository');
        $run = self::canonicalDirectory($runRoot, 'run directory');

        if ($engine !== 'sqlite' && $engine !== 'mariadb') {
            throw new RuntimeException('Unsupported disposable database engine.');
        }

        self::requireValue($configuration, 'APP_ENV', 'testing');
        self::requireValue($configuration, 'APP_URL', 'http://127.0.0.1:18080');
        self::validateKey($configuration['APP_KEY'] ?? '');
        self::requireValue($configuration, 'CACHE_STORE', 'array');
        self::requireValue($configuration, 'SESSION_DRIVER', 'array');
        self::requireValue($configuration, 'QUEUE_CONNECTION', 'sync');
        self::requireValue($configuration, 'MAIL_MAILER', 'array');
        self::requireValue($configuration, 'LOG_CHANNEL', 'single');
        self::requireValue($configuration, 'FILESYSTEM_DISK', 'local');
        self::requireValue($configuration, 'BROADCAST_CONNECTION', 'null');

        $paths = [
            'LARAVEL_STORAGE_PATH' => $run.'/storage',
            'VIEW_COMPILED_PATH' => $run.'/storage/framework/views',
            'APP_CONFIG_CACHE' => $run.'/bootstrap/config.php',
            'APP_SERVICES_CACHE' => $run.'/bootstrap/services.php',
            'APP_PACKAGES_CACHE' => $run.'/bootstrap/packages.php',
            'APP_ROUTES_CACHE' => $run.'/bootstrap/routes.php',
            'APP_EVENTS_CACHE' => $run.'/bootstrap/events.php',
            'MEDIA_STORAGE_PATH' => $run.'/storage/app/media',
            'MEDIA_STAGING_PATH' => $run.'/storage/app/private/media-staging',
            'TMPDIR' => $run.'/tmp',
        ];

        foreach ($paths as $key => $expected) {
            $actual = $configuration[$key] ?? '';

            if ($actual !== $expected || ! self::isWithin($actual, $run)) {
                throw new RuntimeException("{$key} is missing or outside the run directory.");
            }

            self::rejectSymlinkPath($actual, $run);
        }

        foreach (['MERCHANT_QRIS_DECODER_WORKER_PATH', 'QRIS_TEST_FAULT_WORKER_PATH'] as $key) {
            if (isset($configuration[$key]) && (! self::isWithin($configuration[$key], $run) || ! is_file($configuration[$key]) || is_link($configuration[$key]))) {
                throw new RuntimeException("{$key} is not a private run-scoped file.");
            }
        }

        if (self::isWithin($run, $repository.'/storage') || self::isWithin($run, $repository.'/bootstrap/cache')) {
            throw new RuntimeException('The run directory overlaps active repository storage.');
        }

        foreach (['DB_URL', 'DATABASE_URL'] as $key) {
            if (($configuration[$key] ?? '') !== '') {
                throw new RuntimeException("{$key} must be empty for isolated testing.");
            }
        }

        foreach (array_keys($configuration) as $key) {
            if (preg_match('/\A(?:AWS_|MIDTRANS_|REDIS_|SQS_|PAPERTRAIL_|LOG_SLACK_|MAIL_HOST\z|MAIL_PORT\z|MAIL_USERNAME\z|MAIL_PASSWORD\z|MAIL_URL\z|QUEUE_URL\z|BROADCAST_URL\z)/', $key)) {
                throw new RuntimeException('External service configuration is not allowed in isolated tests.');
            }
        }

        if ($engine === 'sqlite') {
            $database = $configuration['DB_DATABASE'] ?? '';

            if (! self::isWithin($database, $run.'/db') || str_starts_with($database, 'file:')) {
                throw new RuntimeException('SQLite database must be a plain file inside the run directory.');
            }

            self::rejectSymlinkPath($database, $run);

            $summary = [
                'engine' => 'sqlite',
                'database' => $database,
                'run_root' => $run,
                'storage_root' => $paths['LARAVEL_STORAGE_PATH'],
            ];

            if (isset($configuration['MERCHANT_QRIS_DECODER_WORKER_PATH'])) {
                $summary['decoder_worker_path'] = $configuration['MERCHANT_QRIS_DECODER_WORKER_PATH'];
            }

            return $summary;
        }

        if ($mariaDbRoot === null) {
            throw new RuntimeException('Disposable MariaDB provisioning root was not explicitly supplied.');
        }

        $mariaRoot = self::canonicalDirectory($mariaDbRoot, 'MariaDB provisioning root');
        $temporaryRoot = realpath(sys_get_temp_dir());

        if ($temporaryRoot === false || ! self::isWithin($mariaRoot, rtrim($temporaryRoot, DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('MariaDB provisioning root must be under the hidden temporary filesystem.');
        }

        if ((fileperms($mariaRoot) & 0077) !== 0) {
            throw new RuntimeException('MariaDB disposable-instance root is not private.');
        }
        $socket = $configuration['DB_SOCKET'] ?? '';
        $schema = $configuration['DB_DATABASE'] ?? '';
        $markerPath = $mariaRoot.'/.cafefinder-disposable-instance';

        $socketMetadata = $socket === '' ? false : @lstat($socket);
        $isSocket = is_array($socketMetadata) && (($socketMetadata['mode'] & 0170000) === 0140000);

        if (! self::isWithin($socket, $mariaRoot) || ! $isSocket || is_link($socket)) {
            throw new RuntimeException('MariaDB socket is not an approved socket inside the disposable instance root.');
        }

        if (! preg_match('/\Acafefinder_test_[a-z0-9_]+\z/', $schema) || ! preg_match('/\Acafefinder_test_[a-z0-9_]+\z/', $configuration['DB_USERNAME'] ?? '')) {
            throw new RuntimeException('MariaDB schema name is outside the disposable test namespace.');
        }

        if (! is_file($markerPath) || is_link($markerPath) || (fileperms($markerPath) & 0077) !== 0) {
            throw new RuntimeException('MariaDB disposable-instance marker is missing or not private.');
        }

        $marker = json_decode((string) file_get_contents($markerPath), true);

        $dataDirectory = is_array($marker) ? realpath((string) ($marker['datadir'] ?? '')) : false;

        if (! is_array($marker)
            || ($marker['schema'] ?? null) !== $schema
            || ($marker['socket'] ?? null) !== $socket
            || $dataDirectory === false
            || ! self::isWithin($dataDirectory, $mariaRoot)) {
            throw new RuntimeException('MariaDB disposable-instance marker does not match the requested target.');
        }

        if (($configuration['DB_CONNECTION'] ?? '') !== 'mariadb' || ($configuration['DB_USERNAME'] ?? '') === '') {
            throw new RuntimeException('MariaDB connection must use an explicitly provisioned synthetic account.');
        }

        if (($configuration['DB_HOST'] ?? '') !== 'localhost') {
            throw new RuntimeException('MariaDB must use the approved local Unix socket and cannot select a network host.');
        }

        return [
            'engine' => 'mariadb',
            'database' => $schema,
            'socket' => $socket,
            'datadir' => rtrim($dataDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR,
            'mariadb_root' => $mariaRoot,
            'run_root' => $run,
            'storage_root' => $paths['LARAVEL_STORAGE_PATH'],
        ];
    }

    private static function validateKey(string $key): void
    {
        $decoded = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        if (! is_string($decoded) || strlen($decoded) !== 32) {
            throw new RuntimeException('APP_KEY must be a synthetic key with 32 decoded bytes.');
        }
    }

    /** @param array<string, string> $configuration */
    private static function requireValue(array $configuration, string $key, string $expected): void
    {
        if (($configuration[$key] ?? null) !== $expected) {
            throw new RuntimeException("{$key} does not match the isolated test policy.");
        }
    }

    private static function canonicalDirectory(string $path, string $label): string
    {
        $canonical = realpath($path);

        if ($canonical === false || ! is_dir($canonical) || is_link($path)) {
            throw new RuntimeException("The {$label} is missing, not a directory, or a symlink.");
        }

        return rtrim($canonical, DIRECTORY_SEPARATOR);
    }

    private static function isWithin(string $path, string $root): bool
    {
        if ($path === '' || ! str_starts_with($path, DIRECTORY_SEPARATOR)) {
            return false;
        }

        foreach (explode(DIRECTORY_SEPARATOR, $path) as $component) {
            if (in_array($component, ['.', '..'], true)) {
                return false;
            }
        }

        $root = rtrim($root, DIRECTORY_SEPARATOR);

        return $path === $root || str_starts_with($path, $root.DIRECTORY_SEPARATOR);
    }

    private static function rejectSymlinkPath(string $path, string $boundary): void
    {
        $boundary = rtrim($boundary, DIRECTORY_SEPARATOR);
        $relative = ltrim(substr($path, strlen($boundary)), DIRECTORY_SEPARATOR);
        $current = $boundary;

        foreach ($relative === '' ? [] : explode(DIRECTORY_SEPARATOR, $relative) as $component) {
            $current .= DIRECTORY_SEPARATOR.$component;

            if (is_link($current)) {
                throw new RuntimeException('A path component inside the run directory is a symlink.');
            }
        }
    }
}
