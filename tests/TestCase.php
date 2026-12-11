<?php

namespace Tests;

use App\Http\Middleware\EnsureCurrentCashierSession;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function actingAsWithCashierSession(User $user): static
    {
        return $this->actingAs($user)->withSession([
            EnsureCurrentCashierSession::SESSION_KEY => $user->cashierSessionFingerprint(),
        ]);
    }
}
