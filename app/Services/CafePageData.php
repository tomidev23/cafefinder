<?php

namespace App\Services;

use App\Models\Cafe;
use App\Models\User;
use App\Services\Cafe\CafeOwnerResolver;
use App\Services\Cafe\OwnerDashboardPageData;
use App\Services\Cafe\PosTerminalPageData;
use App\Services\Cafe\PublicCafePageData;

class CafePageData
{
    public function __construct(
        private readonly PublicCafePageData $publicPages,
        private readonly OwnerDashboardPageData $ownerPages,
        private readonly PosTerminalPageData $posPages,
        private readonly CafeOwnerResolver $cafeContext,
    ) {}

    /** @return array<string, mixed> */
    public function home(): array
    {
        return $this->publicPages->home();
    }

    /** @return array<string, mixed> */
    public function visitor(?User $user): array
    {
        return $this->publicPages->visitor($user);
    }

    /** @return array<string, mixed>|null */
    public function visitorCafeByIdentifier(string $identifier): ?array
    {
        return $this->publicPages->visitorCafeByIdentifier($identifier);
    }

    /** @return array<string, mixed> */
    public function owner(?User $user): array
    {
        return $this->ownerPages->owner($user);
    }

    /** @return array<string, mixed> */
    public function pos(?User $user): array
    {
        return $this->posPages->pos($user);
    }

    public function cafeForUser(?User $user): ?Cafe
    {
        return $this->cafeContext->forUser($user);
    }
}
