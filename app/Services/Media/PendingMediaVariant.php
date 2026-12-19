<?php

namespace App\Services\Media;

final readonly class PendingMediaVariant
{
    public function __construct(
        public string $id,
        public string $variantType,
        public string $objectKey,
        public string $mimeType,
        public int $sizeBytes,
        public int $width,
        public int $height,
    ) {}
}
