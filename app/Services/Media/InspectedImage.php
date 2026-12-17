<?php

namespace App\Services\Media;

final readonly class InspectedImage
{
    public function __construct(
        public string $mimeType,
        public int $sizeBytes,
        public int $width,
        public int $height,
        public int $orientation,
    ) {}
}
