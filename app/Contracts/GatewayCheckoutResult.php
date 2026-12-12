<?php

namespace App\Contracts;

final readonly class GatewayCheckoutResult
{
    public function __construct(
        public bool $accepted,
        public ?string $checkoutUrl = null,
        public ?string $failureCode = null,
        public bool $ambiguous = false,
    ) {}
}
