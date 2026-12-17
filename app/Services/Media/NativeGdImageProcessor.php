<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class NativeGdImageProcessor
{
    public function process(
        UploadedFile $upload,
        InspectedImage $inspection,
        MediaPurpose $purpose = MediaPurpose::CAFE_PROFILE,
    ): ProcessedImage {
        $bytes = file_get_contents((string) $upload->getRealPath());
        $source = $bytes === false ? false : @imagecreatefromstring($bytes);
        unset($bytes);

        if (! $source instanceof \GdImage) {
            $this->reject('Gambar tidak dapat diproses. Unggah ulang file gambar yang valid.');
        }

        $oriented = null;
        $output = null;

        try {
            $oriented = $this->applyOrientation($source, $inspection->orientation);
            if ($oriented !== $source) {
                imagedestroy($source);
                $source = false;
            }

            $sourceWidth = imagesx($oriented);
            $sourceHeight = imagesy($oriented);
            $limits = config('media.'.$purpose->configurationKey());
            $maximumSide = (int) $limits['max_output_side'];
            $scale = min(1.0, $maximumSide / max($sourceWidth, $sourceHeight));
            $outputWidth = max(1, (int) round($sourceWidth * $scale));
            $outputHeight = max(1, (int) round($sourceHeight * $scale));
            $output = $oriented;

            if ($outputWidth !== $sourceWidth || $outputHeight !== $sourceHeight) {
                $output = imagecreatetruecolor($outputWidth, $outputHeight);
                if (! $output instanceof \GdImage) {
                    $this->reject('Gambar tidak dapat diproses karena memori tidak mencukupi.');
                }

                imagealphablending($output, false);
                imagesavealpha($output, true);
                imagefill($output, 0, 0, imagecolorallocatealpha($output, 0, 0, 0, 127));

                if (! imagecopyresampled($output, $oriented, 0, 0, 0, 0, $outputWidth, $outputHeight, $sourceWidth, $sourceHeight)) {
                    $this->reject('Gambar tidak dapat diubah ukurannya.');
                }
            }

            ob_start();
            $encoded = @imagewebp($output, null, (int) $limits['webp_quality']);
            $webp = ob_get_clean();

            if (! $encoded || ! is_string($webp) || ! str_starts_with($webp, 'RIFF') || substr($webp, 8, 4) !== 'WEBP') {
                $this->reject('Gambar tidak dapat disimpan dalam format WebP.');
            }

            $outputMimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($webp);
            if ($outputMimeType !== 'image/webp') {
                $this->reject('Hasil pemrosesan gambar tidak memiliki format WebP yang valid.');
            }

            return new ProcessedImage($webp, $outputMimeType, $outputWidth, $outputHeight);
        } finally {
            if ($output instanceof \GdImage && $output !== $oriented) {
                imagedestroy($output);
            }
            if ($oriented instanceof \GdImage) {
                imagedestroy($oriented);
            }
            if ($source instanceof \GdImage && $source !== $oriented) {
                imagedestroy($source);
            }
        }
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
