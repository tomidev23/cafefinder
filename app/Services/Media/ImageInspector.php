<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class ImageInspector
{
    /** @var array<string, int> */
    private const IMAGE_TYPE_BY_MIME = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png' => IMAGETYPE_PNG,
        'image/webp' => IMAGETYPE_WEBP,
    ];

    public function inspect(UploadedFile $upload, MediaPurpose $purpose = MediaPurpose::CAFE_PROFILE): InspectedImage
    {
        $path = $upload->getRealPath();
        $size = $path !== false && is_file($path) ? filesize($path) : false;
        $limits = config('media.'.$purpose->configurationKey());
        $maximumBytes = (int) $limits['max_input_bytes'];

        if (! $upload->isValid() || $path === false || $size === false || $size < 1 || $size > $maximumBytes
            || ($upload->getSize() !== null && $upload->getSize() > $maximumBytes)) {
            $this->reject('Ukuran file harus maksimal 2 MiB dan file harus dapat dibaca.');
        }

        $bytes = file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            $this->reject('File gambar tidak dapat dibaca.');
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $imageInfo = @getimagesizefromstring($bytes);

        if (! is_string($mimeType) || ! isset(self::IMAGE_TYPE_BY_MIME[$mimeType])
            || ! is_array($imageInfo) || $imageInfo[2] !== self::IMAGE_TYPE_BY_MIME[$mimeType]
            || ! is_int($imageInfo[0] ?? null) || ! is_int($imageInfo[1] ?? null)) {
            $this->reject('Gunakan gambar JPEG, PNG, atau WebP yang valid.');
        }

        if ($mimeType === 'image/jpeg' && ! str_ends_with($bytes, "\xff\xd9")) {
            $this->reject('File JPEG harus berakhir dengan penanda gambar yang valid tanpa data tambahan.');
        }

        $clientMimeType = strtolower(trim((string) $upload->getClientMimeType()));
        if ($clientMimeType !== '' && $clientMimeType !== $mimeType) {
            $this->reject('Tipe file yang dikirim tidak sesuai dengan isi gambar.');
        }

        $width = $imageInfo[0];
        $height = $imageInfo[1];
        $maximumWidth = (int) $limits['max_width'];
        $maximumHeight = (int) $limits['max_height'];
        $maximumPixels = (int) $limits['max_pixels'];

        if ($width < 1 || $height < 1 || $width > $maximumWidth || $height > $maximumHeight
            || $width > intdiv($maximumPixels, $height)) {
            $this->reject('Dimensi gambar maksimal 4096 × 4096 piksel dengan total maksimal 4 juta piksel.');
        }

        if (($mimeType === 'image/png' && $this->isAnimatedPng($bytes))
            || ($mimeType === 'image/webp' && $this->isAnimatedWebp($bytes))) {
            $this->reject('Gambar animasi belum didukung. Unggah gambar diam.');
        }

        return new InspectedImage(
            mimeType: $mimeType,
            sizeBytes: (int) $size,
            width: $width,
            height: $height,
            orientation: $mimeType === 'image/jpeg' ? $this->jpegOrientation($bytes) : 1,
        );
    }

    private function isAnimatedPng(string $bytes): bool
    {
        if (! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            $this->reject('Struktur PNG tidak valid.');
        }

        $offset = 8;
        $length = strlen($bytes);
        $foundEnd = false;

        while ($offset + 12 <= $length) {
            $chunkLength = unpack('Nlength', substr($bytes, $offset, 4))['length'];
            $chunkType = substr($bytes, $offset + 4, 4);

            if ($chunkLength > $length - $offset - 12) {
                $this->reject('Struktur PNG tidak lengkap.');
            }

            if (in_array($chunkType, ['acTL', 'fcTL', 'fdAT'], true)) {
                return true;
            }

            $offset += 12 + $chunkLength;
            if ($chunkType === 'IEND') {
                $foundEnd = true;
                break;
            }
        }

        if (! $foundEnd || $offset !== $length) {
            $this->reject('Struktur PNG tidak valid atau memiliki data tambahan.');
        }

        return false;
    }

    private function isAnimatedWebp(string $bytes): bool
    {
        $length = strlen($bytes);
        if ($length < 12 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
            $this->reject('Struktur WebP tidak valid.');
        }

        $declaredLength = unpack('Vlength', substr($bytes, 4, 4))['length'] + 8;
        if ($declaredLength !== $length) {
            $this->reject('Struktur WebP tidak lengkap atau memiliki data tambahan.');
        }

        $offset = 12;
        while ($offset + 8 <= $length) {
            $chunkType = substr($bytes, $offset, 4);
            $chunkLength = unpack('Vlength', substr($bytes, $offset + 4, 4))['length'];
            $payloadOffset = $offset + 8;

            if ($chunkLength > $length - $payloadOffset) {
                $this->reject('Struktur WebP tidak lengkap.');
            }

            if ($chunkType === 'ANIM' || $chunkType === 'ANMF') {
                return true;
            }

            if ($chunkType === 'VP8X') {
                if ($chunkLength < 10) {
                    $this->reject('Header WebP tidak valid.');
                }

                if ((ord($bytes[$payloadOffset]) & 0x02) !== 0) {
                    return true;
                }
            }

            $offset = $payloadOffset + $chunkLength + ($chunkLength % 2);
        }

        if ($offset !== $length) {
            $this->reject('Struktur WebP tidak valid.');
        }

        return false;
    }

    private function jpegOrientation(string $bytes): int
    {
        if (! str_starts_with($bytes, "\xff\xd8")) {
            $this->reject('Struktur JPEG tidak valid.');
        }

        $length = strlen($bytes);
        $offset = 2;

        while ($offset + 4 <= $length) {
            if (ord($bytes[$offset]) !== 0xFF) {
                $this->reject('Struktur JPEG tidak valid.');
            }

            while ($offset < $length && ord($bytes[$offset]) === 0xFF) {
                $offset++;
            }

            if ($offset >= $length) {
                break;
            }

            $marker = ord($bytes[$offset++]);
            if ($marker === 0xD9 || $marker === 0xDA) {
                break;
            }

            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                continue;
            }

            if ($offset + 2 > $length) {
                $this->reject('Struktur JPEG tidak lengkap.');
            }

            $segmentLength = unpack('nlength', substr($bytes, $offset, 2))['length'];
            if ($segmentLength < 2 || $segmentLength > $length - $offset) {
                $this->reject('Struktur JPEG tidak lengkap.');
            }

            $payloadOffset = $offset + 2;
            $payloadLength = $segmentLength - 2;
            if ($marker === 0xE1 && substr($bytes, $payloadOffset, 6) === "Exif\0\0") {
                return $this->readExifOrientation(substr($bytes, $payloadOffset + 6, $payloadLength - 6));
            }

            $offset += $segmentLength;
        }

        return 1;
    }

    private function readExifOrientation(string $tiff): int
    {
        $length = strlen($tiff);
        if ($length < 8) {
            $this->reject('Metadata orientasi JPEG tidak valid.');
        }

        $byteOrder = substr($tiff, 0, 2);
        if (! in_array($byteOrder, ['II', 'MM'], true)) {
            $this->reject('Metadata orientasi JPEG tidak valid.');
        }

        $shortFormat = $byteOrder === 'II' ? 'v' : 'n';
        $longFormat = $byteOrder === 'II' ? 'V' : 'N';
        if (unpack($shortFormat.'value', substr($tiff, 2, 2))['value'] !== 42) {
            $this->reject('Metadata orientasi JPEG tidak valid.');
        }

        $directoryOffset = unpack($longFormat.'value', substr($tiff, 4, 4))['value'];
        if ($directoryOffset > $length - 2) {
            $this->reject('Metadata orientasi JPEG tidak valid.');
        }

        $entryCount = unpack($shortFormat.'value', substr($tiff, $directoryOffset, 2))['value'];
        $entriesOffset = $directoryOffset + 2;
        if ($entriesOffset > $length - 4
            || $entryCount > intdiv($length - $entriesOffset - 4, 12)) {
            $this->reject('Metadata orientasi JPEG tidak valid.');
        }

        for ($index = 0; $index < $entryCount; $index++) {
            $entry = substr($tiff, $entriesOffset + (12 * $index), 12);
            $tag = unpack($shortFormat.'value', substr($entry, 0, 2))['value'];
            $type = unpack($shortFormat.'value', substr($entry, 2, 2))['value'];
            $count = unpack($longFormat.'value', substr($entry, 4, 4))['value'];

            if ($tag !== 0x0112) {
                continue;
            }

            if ($type !== 3 || $count !== 1) {
                $this->reject('Metadata orientasi JPEG tidak didukung.');
            }

            $orientation = unpack($shortFormat.'value', substr($entry, 8, 2))['value'];
            if ($orientation < 1 || $orientation > 8) {
                $this->reject('Metadata orientasi JPEG tidak valid.');
            }

            return $orientation;
        }

        return 1;
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['image' => $message]);
    }
}
