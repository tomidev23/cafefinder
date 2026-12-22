<?php

namespace Tests\Feature;

use App\Services\MerchantQrisQrDecoder;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('qris-native')]
class MerchantQrisDecoderProcessControlTest extends TestCase
{
    private string $workerPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workerPath = (string) getenv('QRIS_TEST_FAULT_WORKER_PATH');
        $required = getenv('QRIS_NATIVE_TEST_REQUIRED') === '1';
        if (! is_file($this->workerPath) || ! is_executable($this->workerPath) || ! is_executable('/usr/bin/bwrap')) {
            $reason = 'Fault-injection tests require the test-only native fault worker and the approved Bubblewrap boundary.';
            if ($required) {
                self::fail($reason);
            }
            self::markTestSkipped($reason);
        }

        config([
            'merchant_qris.decoder.enabled' => true,
            'merchant_qris.decoder.worker_path' => $this->workerPath,
            'merchant_qris.decoder.timeout_seconds' => 4,
            'merchant_qris.decoder.cpu_seconds' => 2,
            'merchant_qris.decoder.memory_bytes' => 268_435_456,
            'merchant_qris.decoder.max_output_bytes' => 16_384,
            'merchant_qris.decoder.max_concurrent_workers' => 1,
        ]);
    }

    public function test_protocol_and_process_failures_are_rejected_and_release_the_slot(): void
    {
        foreach ([1, 2, 3, 4, 6] as $mode) {
            $this->assertDecodeFails($mode, null);
        }
        $this->assertDecodeFails(5, 'output limit');

        $this->assertSame(hash('sha256', 'a'), $this->decodeMode(0)['payloadSha256']);
    }

    public function test_wall_timeout_kills_hung_child_and_releases_slot(): void
    {
        config(['merchant_qris.decoder.timeout_seconds' => 1]);
        $started = hrtime(true);
        $this->assertDecodeFails(7, 'execution time limit');
        $durationSeconds = (hrtime(true) - $started) / 1_000_000_000;

        self::assertLessThan(2.5, $durationSeconds);
        self::assertSame(hash('sha256', 'a'), $this->decodeMode(0)['payloadSha256']);
    }

    public function test_cpu_and_address_space_limits_reject_fault_workers(): void
    {
        config(['merchant_qris.decoder.timeout_seconds' => 5, 'merchant_qris.decoder.cpu_seconds' => 1]);
        $cpuStarted = hrtime(true);
        $this->assertDecodeFails(8, null);
        self::assertLessThan(4.0, (hrtime(true) - $cpuStarted) / 1_000_000_000);

        $this->assertDecodeFails(9, null);
        self::assertSame(hash('sha256', 'a'), $this->decodeMode(0)['payloadSha256']);
    }

    public function test_cross_process_slot_bound_rejects_saturation_and_releases_after_child_finishes(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('pcntl_waitpid')) {
            self::fail('Native process-control verification requires pcntl.');
        }

        config(['merchant_qris.decoder.timeout_seconds' => 4]);
        $resultPath = tempnam(sys_get_temp_dir(), 'qris-worker-result-');
        self::assertIsString($resultPath);
        $processId = pcntl_fork();
        if ($processId === -1) {
            File::delete($resultPath);
            self::fail('Could not fork the isolated saturation test process.');
        }
        if ($processId === 0) {
            try {
                $this->decodeMode(7);
                file_put_contents($resultPath, 'decoded');
                exit(0);
            } catch (RuntimeException $exception) {
                file_put_contents($resultPath, $exception->getMessage());
                exit(1);
            }
        }

        usleep(150_000);
        $this->assertDecodeFails(7, 'concurrency limit');
        pcntl_waitpid($processId, $status);
        $childResult = (string) file_get_contents($resultPath);
        File::delete($resultPath);
        self::assertTrue(pcntl_wifexited($status));
        self::assertSame(0, pcntl_wexitstatus($status));
        self::assertSame('decoded', $childResult);
        self::assertSame(hash('sha256', 'a'), $this->decodeMode(0)['payloadSha256']);
    }

    /** @return array{status: 'decoded', payloadSha256: string, decoderVersion: string} */
    private function decodeMode(int $mode): array
    {
        $image = imagecreatetruecolor(8, 8);
        imagefill($image, 0, 0, imagecolorallocate($image, $mode, 0, 0));
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        try {
            return app(MerchantQrisQrDecoder::class)->decode($bytes, $image, 8, 8);
        } finally {
            imagedestroy($image);
        }
    }

    private function assertDecodeFails(int $mode, ?string $message = 'unavailable'): void
    {
        try {
            $this->decodeMode($mode);
            self::fail('Fault worker mode '.$mode.' must be rejected.');
        } catch (RuntimeException $exception) {
            if ($message !== null) {
                self::assertStringContainsString($message, $exception->getMessage());
            } else {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }
}
