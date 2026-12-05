<?php

namespace Tests\Unit\Models;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Tests\TestCase;

class CafeTest extends TestCase
{
    public function test_owner_uses_the_owner_id_inverse_relationship(): void
    {
        $relationship = (new Cafe)->owner();

        $this->assertInstanceOf(BelongsTo::class, $relationship);
        $this->assertSame(User::class, $relationship->getRelated()::class);
        $this->assertSame('owner_id', $relationship->getForeignKeyName());
    }

    public function test_cashiers_uses_cafe_id_and_only_returns_cashier_users(): void
    {
        $relationship = (new Cafe)->cashiers();

        $this->assertInstanceOf(HasMany::class, $relationship);
        $this->assertSame(User::class, $relationship->getRelated()::class);
        $this->assertSame('cafe_id', $relationship->getForeignKeyName());
        $this->assertSame(['cashier'], $relationship->getQuery()->getBindings());
    }
}
