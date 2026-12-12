<?php

namespace App\Contracts;

final readonly class GatewayStatusResult
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public bool $found,
        public bool $available,
        public array $data = [],
        public ?string $failureCode = null,
    ) {}
}
