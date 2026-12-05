<?php

namespace Tests\Unit\Models;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Tests\TestCase;

class UserTest extends TestCase
{
    public function test_owned_cafe_uses_the_owner_id_one_to_one_relationship(): void
    {
        $relationship = (new User)->ownedCafe();

        $this->assertInstanceOf(HasOne::class, $relationship);
        $this->assertSame(Cafe::class, $relationship->getRelated()::class);
        $this->assertSame('owner_id', $relationship->getForeignKeyName());
    }

    public function test_cashier_cafe_uses_the_cafe_id_inverse_relationship(): void
    {
        $relationship = (new User)->cafe();

        $this->assertInstanceOf(BelongsTo::class, $relationship);
        $this->assertSame(Cafe::class, $relationship->getRelated()::class);
        $this->assertSame('cafe_id', $relationship->getForeignKeyName());
    }
}
