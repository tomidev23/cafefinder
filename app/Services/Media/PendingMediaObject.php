<?php

namespace App\Services\Media;

final readonly class PendingMediaObject
{
    public function __construct(
        public string $id,
        public int|string $cafeId,
        public string $disk,
        public string $objectKey,
        public string $mimeType,
        public int $sizeBytes,
        public int $width,
        public int $height,
        /** @var list<PendingMediaVariant> */
        public array $variants = [],
    ) {}
}
