<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosPaymentPrototypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_payment_prototype_is_owner_scoped_and_has_no_financial_side_effects(): void
    {
        $this->withoutVite();

        $owner = User::factory()->create([
            'role' => 'owner',
            'email_verified_at' => now(),
        ]);
        Cafe::factory()->create([
            'owner_id' => $owner->getKey(),
            'verification_status' => 'approved',
        ]);

        $this->actingAs($owner)
            ->get('/__dev/pos-payment-prototype')
            ->assertOk()
            ->assertSee('PosPaymentPrototype')
            ->assertSee('10000000');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('order_obligations', 0);
        $this->assertDatabaseCount('order_payment_instructions', 0);
        $this->assertDatabaseCount('order_funding_entries', 0);
    }

    public function test_prototype_has_no_write_route(): void
    {
        $this->post('/__dev/pos-payment-prototype')->assertStatus(405);
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('payments')->count());
    }

    public function test_visitors_cannot_open_the_local_payment_prototype(): void
    {
        $visitor = User::factory()->create([
            'role' => 'visitor',
            'email_verified_at' => now(),
        ]);

        $this->actingAs($visitor)->get('/__dev/pos-payment-prototype')->assertForbidden();
    }
}
