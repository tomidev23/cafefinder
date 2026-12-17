<?php

namespace App\Services\Media;

final readonly class ProcessedImage
{
    public function __construct(
        public string $bytes,
        public string $mimeType,
        public int $width,
        public int $height,
    ) {}
}
