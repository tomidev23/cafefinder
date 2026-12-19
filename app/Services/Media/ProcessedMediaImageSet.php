<?php

namespace App\Services\Media;

final readonly class ProcessedMediaImageSet
{
    /**
     * @param  array<string, ProcessedImage>  $variants
     * @param  array<string, class-string<\Throwable>>  $failedVariants
     */
    public function __construct(
        public ProcessedImage $primary,
        public array $variants,
        public array $failedVariants = [],
    ) {}
}
