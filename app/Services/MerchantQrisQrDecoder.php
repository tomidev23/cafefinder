<?php

namespace App\Services;

use GdImage;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MerchantQrisQrDecoder
{
    private const DECODER_VERSION = '3.2.2';

    private const MAX_PIXELS = 4_000_000;

    private const MAX_PAYLOAD_BYTES = 2953;

    /** @return array{status: 'not_attempted'|'decoded', payloadSha256: ?string, decoderVersion: ?string} */
    public function decode(string $imageBytes, GdImage $image, int $width, int $height): array
    {
        if (! (bool) config('merchant_qris.decoder.enabled', false)) {
            return ['status' => 'not_attempted', 'payloadSha256' => null, 'decoderVersion' => null];
        }

        $workerPath = config('merchant_qris.decoder.worker_path');
        if (! is_string($workerPath) || $workerPath === '' || ! str_starts_with($workerPath, DIRECTORY_SEPARATOR)
            || is_link($workerPath) || ! is_file($workerPath) || ! is_executable($workerPath)) {
            throw new RuntimeException('The approved QR decoder worker is unavailable.');
        }

        $pixels = $width * $height;
        if ($width < 1 || $height < 1 || $pixels > self::MAX_PIXELS
            || strlen($imageBytes) > (int) config('merchant_qris.decoder.max_original_bytes', 2 * 1024 * 1024)) {
            throw new RuntimeException('The QR image exceeds decoder input limits.');
        }

        $ppm = $this->toPortablePixmap($image, $width, $height);
        if (strlen($ppm) > (int) config('merchant_qris.decoder.max_input_bytes', 12_001_000)) {
            throw new RuntimeException('The normalized QR image exceeds decoder input limits.');
        }

        $lock = $this->acquireWorkerSlot();
        if (! is_resource($lock)) {
            throw new RuntimeException('The QR decoder is at its local concurrency limit.');
        }

        try {
            $result = $this->runIsolatedWorker($ppm);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        if ($result['status'] === 'no_symbol') {
            throw new RuntimeException('No readable QR symbol was found in the image.');
        }
        if ($result['status'] === 'multiple_symbols') {
            throw new RuntimeException('The image contains multiple QR symbols. Upload an image with one symbol.');
        }
        if ($result['status'] !== 'decoded' || ! is_string($result['payloadHex'] ?? null)) {
            throw new RuntimeException('The QR image could not be decoded safely.');
        }

        $payload = hex2bin($result['payloadHex']);
        if (! is_string($payload) || strlen($payload) !== $result['payloadByteLength']) {
            throw new RuntimeException('The QR decoder returned an invalid payload.');
        }

        return [
            'status' => 'decoded',
            'payloadSha256' => hash('sha256', $payload),
            'decoderVersion' => self::DECODER_VERSION,
        ];
    }

    private function toPortablePixmap(GdImage $image, int $width, int $height): string
    {
        if (imagesx($image) !== $width || imagesy($image) !== $height) {
            throw new RuntimeException('The QR image could not be decoded safely.');
        }

        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        $ppm = "P6\n{$width} {$height}\n255\n";
        $conversionDeadline = hrtime(true) + ((int) config('merchant_qris.decoder.conversion_timeout_seconds', 2) * 1_000_000_000);
        for ($y = 0; $y < $height; $y++) {
            if ($y % 32 === 0 && hrtime(true) >= $conversionDeadline) {
                throw new RuntimeException('The QR image conversion exceeded its execution time limit.');
            }
            $row = '';
            for ($x = 0; $x < $width; $x++) {
                $color = imagecolorat($image, $x, $y);
                $alpha = ($color >> 24) & 0x7F;
                $opacity = (127 - $alpha) / 127;
                $red = (int) round((($color >> 16) & 0xFF) * $opacity + 255 * (1 - $opacity));
                $green = (int) round((($color >> 8) & 0xFF) * $opacity + 255 * (1 - $opacity));
                $blue = (int) round(($color & 0xFF) * $opacity + 255 * (1 - $opacity));
                $row .= chr($red).chr($green).chr($blue);
            }
            $ppm .= $row;
        }

        return $ppm;
    }

    /** @return resource|false */
    private function acquireWorkerSlot()
    {
        $lockDirectory = storage_path('framework/cache/merchant-qris-decoder');
        if (! is_dir($lockDirectory) && ! @mkdir($lockDirectory, 0700, true) && ! is_dir($lockDirectory)) {
            return false;
        }

        $slots = max(1, min(4, (int) config('merchant_qris.decoder.max_concurrent_workers', 1)));
        for ($slot = 0; $slot < $slots; $slot++) {
            $path = $lockDirectory.DIRECTORY_SEPARATOR.'slot-'.$slot.'.lock';
            if (is_link($path)) {
                continue;
            }
            $handle = @fopen($path, 'c');
            if (is_resource($handle) && flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        return false;
    }

    /** @return array{status: string, payloadHex?: string, payloadByteLength?: int} */
    private function runIsolatedWorker(string $input): array
    {
        $sandbox = (string) config('merchant_qris.decoder.sandbox_path', '/usr/bin/bwrap');
        if ($sandbox !== '/usr/bin/bwrap' || ! is_executable($sandbox)) {
            throw new RuntimeException('The required QR decoder filesystem sandbox is unavailable.');
        }

        $worker = realpath((string) config('merchant_qris.decoder.worker_path'));
        if (! is_string($worker) || is_link($worker)) {
            throw new RuntimeException('The approved QR decoder worker is unavailable.');
        }

        $command = [
            '/usr/bin/prlimit',
            '--cpu='.(int) config('merchant_qris.decoder.cpu_seconds', 2),
            '--as='.(int) config('merchant_qris.decoder.memory_bytes', 268_435_456),
            '--nofile=16',
            '--',
            $sandbox,
            '--die-with-parent',
            '--new-session',
            '--unshare-user',
            '--unshare-net',
            '--ro-bind', $worker, '/decoder',
            '--tmpfs', '/tmp',
            '--clearenv',
            '--', '/decoder',
        ];

        $pipes = [];
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/', [], ['bypass_shell' => true]);
        if (! is_resource($process)) {
            throw new RuntimeException('The isolated QR decoder could not be started.');
        }

        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        $inputOffset = 0;
        $stdout = '';
        $stderrBytes = 0;
        $deadline = hrtime(true) + ((int) config('merchant_qris.decoder.timeout_seconds', 3) * 1_000_000_000);
        $maxOutput = (int) config('merchant_qris.decoder.max_output_bytes', 16_384);
        $finishedInput = false;
        $timedOut = false;
        $outputExceeded = false;
        $observedExitCode = null;

        try {
            while (true) {
                if (hrtime(true) >= $deadline) {
                    $timedOut = true;
                    $this->terminateProcess($process);
                    break;
                }

                $read = [$pipes[1], $pipes[2]];
                $write = $finishedInput ? [] : [$pipes[0]];
                $except = [];
                @stream_select($read, $write, $except, 0, 100_000);

                foreach ($write as $pipe) {
                    $written = @fwrite($pipe, substr($input, $inputOffset, 65_536));
                    if (is_int($written) && $written > 0) {
                        $inputOffset += $written;
                    }
                    if ($inputOffset >= strlen($input)) {
                        fclose($pipes[0]);
                        $finishedInput = true;
                    }
                }

                foreach ($read as $pipe) {
                    $chunk = @fread($pipe, 8192);
                    if (! is_string($chunk) || $chunk === '') {
                        continue;
                    }
                    if ($pipe === $pipes[1]) {
                        $stdout .= $chunk;
                        if (strlen($stdout) > $maxOutput) {
                            $outputExceeded = true;
                            $this->terminateProcess($process);
                            break 2;
                        }
                    } else {
                        $stderrBytes += strlen($chunk);
                        if ($stderrBytes > 4096) {
                            $this->terminateProcess($process);
                            break 2;
                        }
                    }
                }

                $status = proc_get_status($process);
                if (! $status['running']) {
                    $observedExitCode = (int) $status['exitcode'];
                    if (! $finishedInput) {
                        $finishedInput = true;
                        fclose($pipes[0]);
                    }
                    $stdout .= stream_get_contents($pipes[1], max(0, $maxOutput + 1 - strlen($stdout)));
                    break;
                }
            }
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $closeExitCode = proc_close($process);
            $exitCode = $observedExitCode ?? $closeExitCode;
        }

        if ($timedOut) {
            throw new RuntimeException('The QR decoder exceeded its execution time limit.');
        }
        if ($outputExceeded) {
            throw new RuntimeException('The QR decoder exceeded its output limit.');
        }
        if ($exitCode !== 0) {
            Log::warning('Merchant QR decoder sandbox rejected execution.', ['exit_code' => $exitCode]);
            throw new RuntimeException('The isolated QR decoder is unavailable.');
        }

        return $this->parseWorkerOutput($stdout, $maxOutput);
    }

    private function terminateProcess($process): void
    {
        @proc_terminate($process, 15);
        usleep(50_000);
        $status = @proc_get_status($process);
        if (is_array($status) && ($status['running'] ?? false)) {
            @proc_terminate($process, 9);
        }
    }

    /** @return array{status: string, payloadHex?: string, payloadByteLength?: int} */
    private function parseWorkerOutput(string $output, int $maximumBytes): array
    {
        if ($output === '' || strlen($output) > $maximumBytes) {
            throw new RuntimeException('The QR decoder returned an invalid result.');
        }

        if ($output === "{\"protocol_version\":1,\"decoder_version\":\"3.2.2\",\"status\":\"no_symbol\",\"symbol_count\":0}\n") {
            return ['status' => 'no_symbol'];
        }
        if ($output === "{\"protocol_version\":1,\"decoder_version\":\"3.2.2\",\"status\":\"multiple_symbols\",\"symbol_count\":2,\"count_is_lower_bound\":true}\n") {
            return ['status' => 'multiple_symbols'];
        }

        $matched = preg_match('/\A\{"protocol_version":1,"decoder_version":"3\.2\.2","status":"decoded","symbol_count":1,"payload_byte_length":([1-9][0-9]{0,3}),"payload_hex":"([a-fA-F0-9]+)"\}\n\z/D', $output, $matches);
        if ($matched === 1) {
            $byteLength = (int) $matches[1];
            if ($byteLength <= self::MAX_PAYLOAD_BYTES && strlen($matches[2]) === $byteLength * 2) {
                return ['status' => 'decoded', 'payloadHex' => strtolower($matches[2]), 'payloadByteLength' => $byteLength];
            }
        }

        throw new RuntimeException('The QR decoder returned an invalid result.');
    }
}
