<?php

namespace App\Services\Cafe;

use App\Models\Cafe;
use App\Models\User;

class CafeOwnerResolver
{
    public function forUser(?User $user): ?Cafe
    {
        if (! $user) {
            return null;
        }

        return match ($user->role) {
            'owner' => $user->ownedCafe()->first(),
            'cashier' => $user->cafe()->first(),
            default => null,
        };
    }
}
