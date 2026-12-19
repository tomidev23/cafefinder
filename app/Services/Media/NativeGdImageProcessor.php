<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Throwable;

class NativeGdImageProcessor
{
    public function process(
        UploadedFile $upload,
        InspectedImage $inspection,
        MediaPurpose $purpose = MediaPurpose::CAFE_PROFILE,
    ): ProcessedImage {
        return $this->processWithVariants($upload, $inspection, $purpose, [])->primary;
    }

    /** @param array<string, int> $variantTargets */
    public function processWithVariants(
        UploadedFile $upload,
        InspectedImage $inspection,
        MediaPurpose $purpose,
        array $variantTargets,
    ): ProcessedMediaImageSet {
        $bytes = file_get_contents((string) $upload->getRealPath());
        $source = $bytes === false ? false : @imagecreatefromstring($bytes);
        unset($bytes);

        if (! $source instanceof \GdImage) {
            $this->reject('Gambar tidak dapat diproses. Unggah ulang file gambar yang valid.');
        }

        $oriented = null;

        try {
            $oriented = $this->applyOrientation($source, $inspection->orientation);
            if ($oriented !== $source) {
                imagedestroy($source);
                $source = false;
            }

            $sourceWidth = imagesx($oriented);
            $sourceHeight = imagesy($oriented);
            $limits = config('media.'.$purpose->configurationKey());
            $quality = (int) $limits['webp_quality'];
            $primary = $this->render($oriented, (int) $limits['max_output_side'], $quality);
            $generatedDimensions = [$primary->width.'x'.$primary->height => true];
            $variants = [];
            $failedVariants = [];

            foreach ($variantTargets as $variantType => $maximumSide) {
                if (! is_string($variantType) || ! preg_match('/^[a-z][a-z0-9_-]{0,23}$/', $variantType)
                    || ! is_int($maximumSide) || $maximumSide < 1) {
                    continue;
                }

                if ($maximumSide >= max($sourceWidth, $sourceHeight)) {
                    continue;
                }

                $dimensions = $this->dimensionsFor($sourceWidth, $sourceHeight, $maximumSide);
                $dimensionKey = $dimensions['width'].'x'.$dimensions['height'];
                if (isset($generatedDimensions[$dimensionKey])) {
                    continue;
                }

                $generatedDimensions[$dimensionKey] = true;
                try {
                    $variants[$variantType] = $this->render($oriented, $maximumSide, $quality);
                } catch (Throwable $exception) {
                    $failedVariants[$variantType] = $exception::class;
                }
            }

            return new ProcessedMediaImageSet($primary, $variants, $failedVariants);
        } finally {
            if ($oriented instanceof \GdImage) {
                imagedestroy($oriented);
            }
            if ($source instanceof \GdImage && $source !== $oriented) {
                imagedestroy($source);
            }
        }
    }

    private function render(\GdImage $source, int $maximumSide, int $quality): ProcessedImage
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $dimensions = $this->dimensionsFor($sourceWidth, $sourceHeight, $maximumSide);
        $output = $source;

        if ($dimensions['width'] !== $sourceWidth || $dimensions['height'] !== $sourceHeight) {
            $output = imagecreatetruecolor($dimensions['width'], $dimensions['height']);
            if (! $output instanceof \GdImage) {
                $this->reject('Gambar tidak dapat diproses karena memori tidak mencukupi.');
            }

            imagealphablending($output, false);
            imagesavealpha($output, true);
            imagefill($output, 0, 0, imagecolorallocatealpha($output, 0, 0, 0, 127));

            if (! imagecopyresampled(
                $output,
                $source,
                0,
                0,
                0,
                0,
                $dimensions['width'],
                $dimensions['height'],
                $sourceWidth,
                $sourceHeight,
            )) {
                imagedestroy($output);
                $this->reject('Gambar tidak dapat diubah ukurannya.');
            }
        }

        try {
            ob_start();
            $encoded = @imagewebp($output, null, $quality);
            $webp = ob_get_clean();

            if (! $encoded || ! is_string($webp) || ! str_starts_with($webp, 'RIFF') || substr($webp, 8, 4) !== 'WEBP') {
                $this->reject('Gambar tidak dapat disimpan dalam format WebP.');
            }

            $outputMimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($webp);
            if ($outputMimeType !== 'image/webp') {
                $this->reject('Hasil pemrosesan gambar tidak memiliki format WebP yang valid.');
            }

            return new ProcessedImage($webp, $outputMimeType, $dimensions['width'], $dimensions['height']);
        } finally {
            if ($output instanceof \GdImage && $output !== $source) {
                imagedestroy($output);
            }
        }
    }

    /** @return array{width: int, height: int} */
    private function dimensionsFor(int $sourceWidth, int $sourceHeight, int $maximumSide): array
    {
        $scale = min(1.0, $maximumSide / max($sourceWidth, $sourceHeight));

        return [
            'width' => max(1, (int) round($sourceWidth * $scale)),
            'height' => max(1, (int) round($sourceHeight * $scale)),
        ];
    }

    private function applyOrientation(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4], true)) {
            if (! imageflip($image, $orientation === 2 ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL)) {
                $this->reject('Orientasi gambar tidak dapat dinormalisasi.');
            }

            return $image;
        }

        $clockwise = in_array($orientation, [5, 6, 7], true);
        $counterClockwise = $orientation === 8;
        if ($clockwise || $counterClockwise) {
            $background = imagecolorallocatealpha($image, 0, 0, 0, 127);
            $rotated = imagerotate($image, $clockwise ? -90 : 90, $background);
            if (! $rotated instanceof \GdImage) {
                $this->reject('Orientasi gambar tidak dapat dinormalisasi.');
            }

            imagealphablending($rotated, false);
            imagesavealpha($rotated, true);
            if (in_array($orientation, [5, 7], true)) {
                $flipMode = $orientation === 5 ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL;
                if (! imageflip($rotated, $flipMode)) {
                    imagedestroy($rotated);
                    $this->reject('Orientasi gambar tidak dapat dinormalisasi.');
                }
            }

            return $rotated;
        }

        if ($orientation === 3) {
            $rotated = imagerotate($image, 180, imagecolorallocatealpha($image, 0, 0, 0, 127));
            if (! $rotated instanceof \GdImage) {
                $this->reject('Orientasi gambar tidak dapat dinormalisasi.');
            }

            imagealphablending($rotated, false);
            imagesavealpha($rotated, true);

            return $rotated;
        }

        return $image;
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['image' => $message]);
    }
}
