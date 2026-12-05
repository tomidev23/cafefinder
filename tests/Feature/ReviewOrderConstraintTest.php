<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReviewOrderConstraintTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_order_can_be_referenced_by_only_one_review(): void
    {
        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create();
        $anotherCafe = Cafe::factory()->create();
        $anotherVisitor = User::factory()->create();
        $orderId = $this->createOrder($cafe, $visitor);

        $this->createReview($cafe, $visitor, $orderId);

        try {
            $this->createReview($anotherCafe, $anotherVisitor, $orderId);
        } catch (QueryException) {
            $this->assertDatabaseCount('reviews', 1);

            return;
        }

        $this->fail('The database should reject a second review for the same order.');
    }

    public function test_multiple_reviews_without_an_order_are_allowed(): void
    {
        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create();

        $this->createReview($cafe, $visitor, null);
        $this->createReview($cafe, $visitor, null);

        $this->assertDatabaseCount('reviews', 2);
    }

    public function test_order_referenced_by_a_review_cannot_be_deleted(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('The foreign-key action migration is not applied on SQLite.');
        }

        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create();
        $orderId = $this->createOrder($cafe, $visitor);

        $this->createReview($cafe, $visitor, $orderId);

        $this->expectException(QueryException::class);

        DB::table('orders')->where('id', $orderId)->delete();
    }

    private function createOrder(Cafe $cafe, User $visitor): int
    {
        return DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'order_code' => 'REVIEW-ORDER-001',
            'order_type' => 'dine-in',
            'subtotal' => 1000,
            'total_amount' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createReview(Cafe $cafe, User $visitor, ?int $orderId): void
    {
        DB::table('reviews')->insert([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'order_id' => $orderId,
            'rating' => 5,
            'content' => 'Rasa kopi seimbang dan pelayanan ramah.',
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
