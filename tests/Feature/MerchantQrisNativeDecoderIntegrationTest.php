<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\MerchantQrisInstrument;
use App\Models\User;
use App\Services\MerchantQrisConfiguration;
use App\Services\MerchantQrisQrDecoder;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('qris-native')]
class MerchantQrisNativeDecoderIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private string $temporaryRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $worker = (string) config('merchant_qris.decoder.worker_path');
        $required = getenv('QRIS_NATIVE_TEST_REQUIRED') === '1';
        $validWorker = is_file($worker)
            && is_executable($worker)
            && hash_file('sha256', $worker) === 'd78c250827b83659f5944a32ae0051031a96395297825ef9e52a986e4ceeb2e2';
        $validSandbox = is_executable('/usr/bin/bwrap');

        if (! $validWorker || ! $validSandbox || ! config('merchant_qris.decoder.enabled')) {
            $reason = 'Native QR integration requires the pinned ZXing worker, /usr/bin/bwrap, and decoder-enabled test configuration.';
            if ($required) {
                self::fail($reason);
            }
            self::markTestSkipped($reason);
        }

        $this->temporaryRoot = storage_path('app/private/merchant-qris-native-'.uniqid('', true));
        config(['filesystems.disks.merchant-qris.root' => $this->temporaryRoot]);
        Storage::forgetDisk('merchant-qris');
    }

    protected function tearDown(): void
    {
        if (isset($this->temporaryRoot)) {
            File::deleteDirectory($this->temporaryRoot);
            Storage::forgetDisk('merchant-qris');
        }

        parent::tearDown();
    }

    public function test_approved_worker_decodes_single_and_unicode_payloads_without_marking_qris_valid(): void
    {
        $decoder = app(MerchantQrisQrDecoder::class);

        foreach (['CafeFinder test fixture: not payment data', 'Kopi fiktif — 東京 ☕'] as $payload) {
            $bytes = $this->qrPng($payload);
            $image = imagecreatefromstring($bytes);
            self::assertInstanceOf(\GdImage::class, $image);

            try {
                $result = $decoder->decode($bytes, $image, imagesx($image), imagesy($image));
            } finally {
                imagedestroy($image);
            }

            self::assertSame('decoded', $result['status']);
            self::assertSame(hash('sha256', $payload), $result['payloadSha256']);
            self::assertSame('3.2.2', $result['decoderVersion']);
        }

        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->getKey()]);
        $instrument = app(MerchantQrisConfiguration::class)->uploadCandidate(
            $cafe,
            $owner,
            $this->upload($this->qrPng('CafeFinder fixture upload only')),
            $this->identity(),
        );
        self::assertSame('decoded', $instrument->qr_decoding_status);
        self::assertSame('pending', $instrument->structural_validation_status);
        self::assertSame('unverified', $instrument->merchantProfile->ownership_status);
        self::assertSame('unproven', $instrument->merchantProfile->provider_authorization_status);
    }

    public function test_approved_worker_rejects_multiple_and_non_qr_images(): void
    {
        $first = $this->qrPng('synthetic fixture one');
        $second = $this->qrPng('synthetic fixture two');
        $samePair = $this->composePair($first, $first);
        $distinctPair = $this->composePair($first, $second);
        $differentSizePair = $this->composePair($first, $this->qrPng('different size', 240));

        foreach ([$samePair, $distinctPair, $differentSizePair] as $bytes) {
            $this->assertDecodeFails($bytes, 'multiple QR symbols');
        }

        $decorative = imagecreatetruecolor(240, 180);
        imagefill($decorative, 0, 0, imagecolorallocate($decorative, 240, 230, 220));
        ob_start();
        imagepng($decorative);
        $bytes = (string) ob_get_clean();
        imagedestroy($decorative);
        $this->assertDecodeFails($bytes, 'No readable QR symbol');
    }

    public function test_failed_native_decode_does_not_replace_current_instrument(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->getKey()]);
        $service = app(MerchantQrisConfiguration::class);
        $current = $service->uploadCandidate($cafe, $owner, $this->upload($this->qrPng('synthetic current')), $this->identity());
        $service->activate($cafe, $owner, $current);
        $currentBytes = Storage::disk('merchant-qris')->get($current->object_key);

        try {
            $service->uploadCandidate($cafe, $owner, $this->upload($this->decorativePng()), $this->identity());
            self::fail('The decorative replacement should be rejected by the actual worker.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('No readable QR symbol', (string) ($exception->errors()['image'][0] ?? ''));
        }

        self::assertSame(1, MerchantQrisInstrument::query()->count());
        self::assertSame('current', $current->fresh()->configuration_status);
        self::assertSame($currentBytes, Storage::disk('merchant-qris')->get($current->object_key));
    }

    private function assertDecodeFails(string $bytes, string $message): void
    {
        $image = imagecreatefromstring($bytes);
        if (! $image instanceof \GdImage) {
            self::fail('Fixture creation failed to produce a valid raster image.');
        }

        try {
            app(MerchantQrisQrDecoder::class)->decode($bytes, $image, imagesx($image), imagesy($image));
            self::fail('The synthetic fixture should not decode as one QR symbol.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        } finally {
            imagedestroy($image);
        }
    }

    private function qrPng(string $payload, int $size = 420): string
    {
        return (new Writer(new GDLibRenderer($size)))->writeString($payload, 'UTF-8');
    }

    private function composePair(string $firstBytes, string $secondBytes): string
    {
        $first = imagecreatefromstring($firstBytes);
        $second = imagecreatefromstring($secondBytes);
        self::assertInstanceOf(\GdImage::class, $first);
        self::assertInstanceOf(\GdImage::class, $second);
        $canvas = imagecreatetruecolor(imagesx($first) + imagesx($second) + 40, max(imagesy($first), imagesy($second)) + 40);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $first, 10, 10, 0, 0, imagesx($first), imagesy($first));
        imagecopy($canvas, $second, imagesx($first) + 30, 10, 0, 0, imagesx($second), imagesy($second));
        ob_start();
        imagepng($canvas);
        $bytes = (string) ob_get_clean();
        imagedestroy($first);
        imagedestroy($second);
        imagedestroy($canvas);

        return $bytes;
    }

    private function decorativePng(): string
    {
        $image = imagecreatetruecolor(420, 420);
        imagefill($image, 0, 0, imagecolorallocate($image, 240, 230, 220));
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function upload(string $bytes): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('synthetic-fixture.png', $bytes);
    }

    /** @return array{merchantProfileId: null, providerLabel: string, registeredMerchantName: string, outletLabel: null, merchantIdentifier: null} */
    private function identity(): array
    {
        return [
            'merchantProfileId' => null,
            'providerLabel' => 'Synthetic fixture only',
            'registeredMerchantName' => 'CafeFinder nonpayable test fixture',
            'outletLabel' => null,
            'merchantIdentifier' => null,
        ];
    }
}
