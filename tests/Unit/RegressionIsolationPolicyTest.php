<?php

declare(strict_types=1);

namespace Tests\Unit;

use CafeFinder\Testing\RegressionIsolationPolicy;
use Closure;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

require_once dirname(__DIR__, 2).'/tools/testing/RegressionIsolationPolicy.php';

final class RegressionIsolationPolicyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/cfi-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        mkdir($this->root.'/repo', 0700);
        mkdir($this->root.'/repo/storage', 0700);
        mkdir($this->root.'/run', 0700);
        mkdir($this->root.'/run/db', 0700);
        mkdir($this->root.'/run/storage', 0700);
        mkdir($this->root.'/run/storage/framework/views', 0700, true);
        mkdir($this->root.'/run/bootstrap', 0700);
        mkdir($this->root.'/run/tmp', 0700);
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->root);
    }

    public function test_accepts_explicit_isolated_sqlite_configuration(): void
    {
        $configuration = $this->configuration();
        touch($configuration['DB_DATABASE']);

        $summary = RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'sqlite');

        $this->assertSame('sqlite', $summary['engine']);
        $this->assertSame($configuration['DB_DATABASE'], $summary['database']);
    }

    public function test_rejects_missing_or_shared_storage_configuration(): void
    {
        $configuration = $this->configuration();
        unset($configuration['LARAVEL_STORAGE_PATH']);

        $this->expectException(RuntimeException::class);
        RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'sqlite');
    }

    public function test_rejects_repository_storage_and_database_outside_run_root(): void
    {
        $configuration = $this->configuration();
        $configuration['LARAVEL_STORAGE_PATH'] = $this->root.'/repo/storage';

        try {
            RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'sqlite');
            $this->fail('Shared repository storage should be rejected.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $configuration = $this->configuration();
        $configuration['DB_DATABASE'] = $this->root.'/repo/database.sqlite';

        $this->expectException(RuntimeException::class);
        RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'sqlite');
    }

    public function test_rejects_invalid_synthetic_key_shared_cache_session_and_external_services(): void
    {
        $configuration = $this->configuration();
        $configuration['APP_KEY'] = 'not-a-valid-key';

        try {
            RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'sqlite');
            $this->fail('Invalid application key should be rejected.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        foreach ([
            ['CACHE_STORE', 'file'],
            ['SESSION_DRIVER', 'file'],
            ['LOG_CHANNEL', 'stderr'],
            ['MAIL_HOST', 'smtp.invalid'],
            ['AWS_ACCESS_KEY_ID', 'synthetic-canary'],
        ] as [$key, $value]) {
            $configuration = $this->configuration();
            $configuration[$key] = $value;

            try {
                RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'sqlite');
                $this->fail("Unsafe {$key} should be rejected.");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_rejects_symlink_escape_and_unsupported_database_target(): void
    {
        symlink($this->root.'/repo/storage', $this->root.'/run/storage-link');
        $configuration = $this->configuration();
        $configuration['LARAVEL_STORAGE_PATH'] = $this->root.'/run/storage-link';

        try {
            RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'sqlite');
            $this->fail('A symlink path should be rejected.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $configuration = $this->configuration();

        $this->expectException(RuntimeException::class);
        RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'mariadb');
    }

    public function test_rejects_shared_view_and_bootstrap_cache_paths(): void
    {
        foreach (['VIEW_COMPILED_PATH', 'APP_CONFIG_CACHE', 'APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE'] as $key) {
            $configuration = $this->configuration();
            $configuration[$key] = $this->root.'/repo/storage/'.$key;

            try {
                RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'sqlite');
                $this->fail("Shared {$key} should be rejected.");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_rejects_unapproved_mariadb_socket_and_schema_without_bootstrapping(): void
    {
        $socketPath = $this->root.'/outside.sock';
        $server = stream_socket_server('unix://'.$socketPath, $errorCode, $errorMessage);
        $this->assertIsResource($server, $errorMessage);
        $configuration = $this->configuration();
        $configuration['DB_CONNECTION'] = 'mysql';
        $configuration['DB_DATABASE'] = 'cafefinder_test_synthetic';
        $configuration['DB_SOCKET'] = $socketPath;
        $configuration['DB_USERNAME'] = 'cafefinder_test_synthetic';
        $configuration['DB_HOST'] = 'localhost';
        $markerPath = $this->root.'/run/.cafefinder-disposable-instance';
        file_put_contents($markerPath, json_encode(['schema' => $configuration['DB_DATABASE'], 'socket' => $socketPath], JSON_THROW_ON_ERROR));
        chmod($markerPath, 0600);

        try {
            RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'mariadb', $this->root.'/run');
            $this->fail('A socket outside the approved instance root should be rejected.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        } finally {
            fclose($server);
            unlink($socketPath);
        }
    }

    public function test_rejects_missing_mariadb_marker_and_socket(): void
    {
        [$configuration, $socket, $server, $instanceRoot] = $this->mariaTarget();

        try {
            $this->assertRejected(fn () => RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'mariadb', $instanceRoot));

            $configuration['DB_SOCKET'] = $instanceRoot.'/db/not-created.sock';
            $this->writeMariaMarker($instanceRoot, $configuration['DB_DATABASE'], $configuration['DB_SOCKET'], $instanceRoot);
            $this->assertRejected(fn () => RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'mariadb', $instanceRoot));
        } finally {
            fclose($server);
            if (file_exists($socket)) {
                unlink($socket);
            }
        }
    }

    public function test_rejects_wrong_mariadb_marker_schema_and_datadir(): void
    {
        [$configuration, $socket, $server, $instanceRoot] = $this->mariaTarget();

        try {
            $this->writeMariaMarker($instanceRoot, 'cafefinder_test_wrong', $socket, $instanceRoot);
            $this->assertRejected(fn () => RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'mariadb', $instanceRoot));

            $this->writeMariaMarker($instanceRoot, $configuration['DB_DATABASE'], $socket, $this->root.'/repo');
            $this->assertRejected(fn () => RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'mariadb', $instanceRoot));
        } finally {
            fclose($server);
            if (file_exists($socket)) {
                unlink($socket);
            }
        }
    }

    public function test_rejects_mariadb_instance_root_symlink(): void
    {
        [$configuration, $socket, $server, $instanceRoot] = $this->mariaTarget();
        $symlink = $this->root.'/instance-link';
        symlink($instanceRoot, $symlink);

        try {
            $this->expectException(RuntimeException::class);
            RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'mariadb', $symlink);
        } finally {
            fclose($server);
            if (file_exists($socket)) {
                unlink($socket);
            }
            unlink($symlink);
        }
    }

    public function test_shared_storage_rejection_leaves_synthetic_canary_unchanged(): void
    {
        $canary = $this->root.'/repo/storage/synthetic-canary.txt';
        file_put_contents($canary, 'synthetic-canary-v1');
        $configuration = $this->configuration();
        $configuration['LARAVEL_STORAGE_PATH'] = $this->root.'/repo/storage';

        try {
            RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'sqlite');
            $this->fail('The runner policy should reject shared storage before any application process starts.');
        } catch (RuntimeException) {
            $this->assertSame('synthetic-canary-v1', file_get_contents($canary));
        }
    }

    public function test_rejects_path_traversal_even_when_string_has_run_root_prefix(): void
    {
        $configuration = $this->configuration();
        $configuration['DB_DATABASE'] = $this->root.'/run/db/../../repo/database.sqlite';

        $this->expectException(RuntimeException::class);
        RegressionIsolationPolicy::validate($configuration, $this->root.'/repo', $this->root.'/run', 'sqlite');
    }

    /** @return array<string, string> */
    private function configuration(): array
    {
        $run = $this->root.'/run';

        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'APP_URL' => 'http://127.0.0.1:18080',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'LOG_CHANNEL' => 'single',
            'FILESYSTEM_DISK' => 'local',
            'BROADCAST_CONNECTION' => 'null',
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
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $run.'/db/test.sqlite',
            'DB_URL' => '',
            'DATABASE_URL' => '',
        ];
    }

    /** @return array{array<string, string>, string, resource, string} */
    private function mariaTarget(): array
    {
        $instanceRoot = $this->root.'/run/maria-instance';
        $socketPath = $instanceRoot.'/db/test.sock';
        mkdir($instanceRoot.'/db', 0700, true);
        $server = stream_socket_server('unix://'.$socketPath, $errorCode, $errorMessage);
        $this->assertIsResource($server, $errorMessage);
        $configuration = $this->configuration();
        $configuration['DB_CONNECTION'] = 'mariadb';
        $configuration['DB_DATABASE'] = 'cafefinder_test_policy';
        $configuration['DB_HOST'] = 'localhost';
        $configuration['DB_SOCKET'] = $socketPath;
        $configuration['DB_USERNAME'] = 'cafefinder_test_policy';
        $configuration['DB_PASSWORD'] = 'synthetic-only';
        $this->writeMariaMarker($instanceRoot, $configuration['DB_DATABASE'], $socketPath, $instanceRoot);

        return [$configuration, $socketPath, $server, $instanceRoot];
    }

    private function writeMariaMarker(string $root, string $schema, string $socket, string $datadir): void
    {
        $marker = $root.'/.cafefinder-disposable-instance';
        file_put_contents($marker, json_encode(['schema' => $schema, 'socket' => $socket, 'datadir' => rtrim($datadir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR], JSON_THROW_ON_ERROR));
        chmod($marker, 0600);
    }

    private function assertRejected(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Unsafe MariaDB identity configuration should be rejected before bootstrap.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
    }
}
