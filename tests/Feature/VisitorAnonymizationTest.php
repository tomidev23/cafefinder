<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VisitorAnonymizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_anonymization_preserves_financial_history_and_revokes_identity(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $visitor = User::factory()->create(['role' => 'visitor', 'phone' => '08123456789', 'google_id' => 'google-visitor']);
        $originalEmail = $visitor->email;
        $menu = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id, 'name' => 'Coffee', 'price' => '10000.00',
        ]);
        $order = DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'order_code' => 'VISITOR-OLD',
            'order_type' => 'take-away', 'status' => 'completed', 'subtotal' => '10000.00',
            'total_amount' => '10000.00', 'note' => 'Call '.$originalEmail,
        ]);
        DB::table('order_items')->insert([
            'order_id' => $order, 'menu_item_id' => $menu, 'quantity' => 1,
            'unit_price' => '10000.00', 'total_price' => '10000.00',
        ]);
        DB::table('payments')->insert([
            'order_id' => $order, 'method' => 'cash', 'status' => 'paid', 'amount' => '10000.00',
        ]);
        $reservation = DB::table('reservations')->insertGetId([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'booking_code' => 'VISITOR-RES',
            'reservation_date' => today(), 'time_slot' => '12:00-14:00', 'guests' => 2,
            'notes' => 'Phone 08123456789', 'status' => 'completed',
        ]);
        $review = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'order_id' => $order,
            'rating' => 5, 'content' => 'Contact '.$originalEmail,
        ]);
        DB::table('review_replies')->insert([
            'review_id' => $review, 'user_id' => $visitor->id,
            'content' => 'Phone 08123456789',
        ]);
        DB::table('favorites')->insert(['user_id' => $visitor->id, 'cafe_id' => $cafe->id]);
        DB::table('password_reset_tokens')->insert(['email' => $originalEmail, 'token' => 'old-token']);
        DB::table('sessions')->insert([
            'id' => 'old-session', 'user_id' => $visitor->id, 'payload' => 'old-session',
            'last_activity' => time(),
        ]);

        $this->actingAs($visitor)->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect('/');

        $account = $visitor->fresh();
        $this->assertNotNull($account->deactivated_at);
        $this->assertSame('Pengunjung Anonim', $account->name);
        $this->assertStringEndsWith('@deleted.invalid', $account->email);
        $this->assertNull($account->phone);
        $this->assertNull($account->google_id);
        $this->assertNull($account->remember_token);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $originalEmail]);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-session']);
        $this->assertDatabaseMissing('favorites', ['user_id' => $visitor->id]);
        $this->assertDatabaseHas('orders', ['id' => $order, 'user_id' => null, 'note' => null, 'total_amount' => '10000.00']);
        $this->assertDatabaseHas('order_items', ['order_id' => $order, 'unit_price' => '10000.00']);
        $this->assertDatabaseHas('payments', ['order_id' => $order, 'amount' => '10000.00', 'status' => 'paid']);
        $this->assertDatabaseHas('reservations', ['id' => $reservation, 'user_id' => $visitor->id, 'notes' => null]);
        $this->assertDatabaseHas('reviews', ['id' => $review, 'order_id' => null]);
        $this->assertNotNull(DB::table('reviews')->where('id', $review)->value('moderation_pending_at'));
        $this->assertSame(0, DB::table('cafes')->where('id', $cafe->id)->value('reviews_count'));
        $this->assertEquals(0, (float) DB::table('cafes')->where('id', $cafe->id)->value('rating'));
        $this->assertNotNull(DB::table('review_replies')->where('review_id', $review)->value('moderation_pending_at'));
        $this->actingAs($owner)->get(route('dashboard.role', 'owner'))->assertOk()->assertDontSee($originalEmail);
        $this->actingAs($account)->get(route('dashboard.role', 'visitor'))->assertRedirect();
        $this->post(route('login'), ['email' => $originalEmail, 'password' => 'password'])->assertSessionHasErrors('email');
    }
}
