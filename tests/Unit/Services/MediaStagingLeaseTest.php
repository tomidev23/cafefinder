<?php

namespace Tests\Unit\Services;

use App\Services\Media\MediaStagingLease;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class MediaStagingLeaseTest extends TestCase
{
    private string $temporaryRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryRoot = sys_get_temp_dir().'/cafefinder-staging-lease-'.(string) Str::ulid();
        mkdir($this->temporaryRoot, 0700, true);
        config(['media.staging_lock_path' => $this->temporaryRoot.'/locks']);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->temporaryRoot);

        parent::tearDown();
    }

    public function test_acquire_and_try_acquire_create_a_missing_lock_directory(): void
    {
        $blockingLease = MediaStagingLease::acquire((string) Str::ulid());
        $nonBlockingLease = MediaStagingLease::tryAcquire((string) Str::ulid());

        try {
            $this->assertDirectoryExists($this->temporaryRoot.'/locks');
            $this->assertIsObject($nonBlockingLease);
        } finally {
            $blockingLease->release(removeLockFile: true);
            $nonBlockingLease?->release(removeLockFile: true);
        }
    }

    public function test_acquire_and_try_acquire_accept_an_existing_lock_directory(): void
    {
        mkdir($this->temporaryRoot.'/locks', 0700);

        $blockingLease = MediaStagingLease::acquire((string) Str::ulid());
        $nonBlockingLease = MediaStagingLease::tryAcquire((string) Str::ulid());

        try {
            $this->assertIsObject($blockingLease);
            $this->assertIsObject($nonBlockingLease);
        } finally {
            $blockingLease->release(removeLockFile: true);
            $nonBlockingLease?->release(removeLockFile: true);
        }
    }

    public function test_concurrent_first_use_allows_both_acquire_calls_to_create_distinct_leases(): void
    {
        $this->assertConcurrentFirstUseCreatesBothLeases(false);
    }

    public function test_concurrent_first_use_allows_both_try_acquire_calls_to_create_distinct_leases(): void
    {
        $this->assertConcurrentFirstUseCreatesBothLeases(true);
    }

    public function test_lock_directory_regular_file_and_symlink_are_rejected(): void
    {
        $lockPath = $this->temporaryRoot.'/locks';
        file_put_contents($lockPath, 'not a directory');

        try {
            MediaStagingLease::acquire((string) Str::ulid());
            $this->fail('A regular file must not be accepted as the lock directory.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The private media staging lock path is not a directory.', $exception->getMessage());
        }

        unlink($lockPath);
        $target = $this->temporaryRoot.'/directory-target';
        mkdir($target, 0700);
        symlink($target, $lockPath);

        try {
            MediaStagingLease::tryAcquire((string) Str::ulid());
            $this->fail('A symbolic link must not be accepted as the lock directory.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The private media staging lock directory cannot be a symbolic link.', $exception->getMessage());
        }
    }

    public function test_lock_file_symlinks_and_genuine_directory_creation_failures_are_rejected(): void
    {
        $lockPath = $this->temporaryRoot.'/locks';
        mkdir($lockPath, 0700);
        $operationId = (string) Str::ulid();
        $outsideFile = $this->temporaryRoot.'/outside-lock';
        file_put_contents($outsideFile, 'untouched');
        symlink($outsideFile, $lockPath.'/'.$operationId.'.lock');

        try {
            MediaStagingLease::acquire($operationId);
            $this->fail('A symbolic link must not be accepted as an operation lock.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The private media staging lock cannot be a symbolic link.', $exception->getMessage());
        }

        try {
            MediaStagingLease::tryAcquire($operationId);
            $this->fail('A symbolic link must not be accepted as a non-blocking operation lock.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The private media staging lock cannot be a symbolic link.', $exception->getMessage());
        }

        $blockerPath = $this->temporaryRoot.'/parent-file';
        file_put_contents($blockerPath, 'not a directory');
        config(['media.staging_lock_path' => $blockerPath.'/locks']);

        try {
            MediaStagingLease::tryAcquire((string) Str::ulid());
            $this->fail('A filesystem path blocked by a regular file must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The private media staging lock directory could not be created.', $exception->getMessage());
            $this->assertNotNull($exception->getPrevious());
        }

        $this->assertSame('untouched', file_get_contents($outsideFile));
    }

    public function test_try_acquire_reports_contention_and_a_released_lock_can_be_reacquired(): void
    {
        $operationId = (string) Str::ulid();
        $lease = MediaStagingLease::acquire($operationId);

        try {
            $this->assertNull(MediaStagingLease::tryAcquire($operationId));
            try {
                MediaStagingLease::acquire($operationId);
                $this->fail('A blocking lease must reject a duplicate operation identifier.');
            } catch (RuntimeException $exception) {
                $this->assertSame('A media staging operation with this identifier is already active.', $exception->getMessage());
            }
        } finally {
            $lease->release(removeLockFile: true);
        }

        $reacquiredLease = MediaStagingLease::tryAcquire($operationId);

        try {
            $this->assertIsObject($reacquiredLease);
        } finally {
            $reacquiredLease?->release(removeLockFile: true);
        }
    }

    private function assertConcurrentFirstUseCreatesBothLeases(bool $nonBlocking): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Requires pcntl and local socket pairs for deterministic process synchronization.');
        }

        $this->assertDirectoryDoesNotExist($this->temporaryRoot.'/locks');
        $operationIds = [(string) Str::ulid(), (string) Str::ulid()];
        $channels = [stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0), stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0)];
        $processIds = [];
        $reapedProcessIds = [];

        foreach ($channels as $index => $channel) {
            $processId = pcntl_fork();
            if ($processId === 0) {
                fclose($channel[0]);

                try {
                    $lockDirectory = $this->temporaryRoot.'/locks';
                    clearstatcache(true, $lockDirectory);
                    $directoryWasMissing = ! file_exists($lockDirectory) && ! is_link($lockDirectory);
                    fwrite($channel[1], $directoryWasMissing ? 'M' : 'X');
                    if (fread($channel[1], 1) !== 'G' || ! $directoryWasMissing) {
                        fwrite($channel[1], 'E');
                        exit(2);
                    }

                    $lease = $nonBlocking
                        ? MediaStagingLease::tryAcquire($operationIds[$index])
                        : MediaStagingLease::acquire($operationIds[$index]);
                    if (! $lease instanceof MediaStagingLease) {
                        fwrite($channel[1], 'E');
                        exit(3);
                    }

                    fwrite($channel[1], 'O');
                    $lease->release(removeLockFile: true);
                    exit(0);
                } catch (Throwable) {
                    fwrite($channel[1], 'E');
                    exit(4);
                }
            }

            fclose($channel[1]);
            $processIds[] = $processId;
        }

        try {
            foreach ($channels as $index => $channel) {
                $this->assertSame('M', fread($channel[0], 1), 'Both workers must observe the missing parent before creation is released.');
            }

            foreach ($channels as $channel) {
                fwrite($channel[0], 'G');
            }

            foreach ($channels as $channel) {
                $this->assertSame('O', fread($channel[0], 1), 'Each worker must acquire its own operation lease.');
            }

            foreach ($processIds as $processId) {
                $status = 0;
                $this->assertSame($processId, pcntl_waitpid($processId, $status));
                $reapedProcessIds[] = $processId;
                $this->assertTrue(pcntl_wifexited($status));
                $this->assertSame(0, pcntl_wexitstatus($status));
            }

            $this->assertDirectoryExists($this->temporaryRoot.'/locks');
            $this->assertSame([], array_values(array_diff(scandir($this->temporaryRoot.'/locks') ?: [], ['.', '..'])));
        } finally {
            foreach ($channels as $channel) {
                if (is_resource($channel[0])) {
                    @fwrite($channel[0], 'G');
                }
            }

            foreach ($processIds as $processId) {
                if (! in_array($processId, $reapedProcessIds, true)) {
                    pcntl_waitpid($processId, $status);
                }
            }

            foreach ($channels as $channel) {
                if (is_resource($channel[0])) {
                    fclose($channel[0]);
                }
            }
        }
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory) || is_link($directory)) {
            if (is_file($directory) || is_link($directory)) {
                unlink($directory);
            }

            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.'/'.$entry;
            if (is_dir($path) && ! is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}
