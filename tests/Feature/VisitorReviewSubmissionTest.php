<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VisitorReviewSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_matching_completed_paid_order_creates_a_verified_review_for_the_authenticated_visitor(): void
    {
        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $anotherUser = User::factory()->create(['role' => 'visitor']);
        $orderId = $this->createOrder($cafe, $visitor);
        $this->createPayment($orderId, 'paid');
        $dashboardUrl = route('dashboard.role', ['role' => 'visitor']);

        $this->actingAs($visitor)
            ->from($dashboardUrl)
            ->post(route('visitor.reviews.store'), [
                'cafe_id' => $cafe->id,
                'order_id' => $orderId,
                'user_id' => $anotherUser->id,
                'rating' => 5,
                'content' => 'Kopi dan pelayanannya sangat memuaskan.',
                'verified' => false,
            ])
            ->assertRedirect($dashboardUrl);

        $this->assertDatabaseHas('reviews', [
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'order_id' => $orderId,
            'rating' => 5,
            'verified' => true,
        ]);
        $this->assertDatabaseMissing('reviews', [
            'user_id' => $anotherUser->id,
        ]);

        $this->actingAs($visitor)
            ->get($dashboardUrl)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('latestVerifiedReview.cafeId', $cafe->id)
                ->where('latestVerifiedReview.rating', 5)
                ->where('latestVerifiedReview.content', 'Kopi dan pelayanannya sangat memuaskan.')
                ->where('latestVerifiedReview.verified', true));
    }

    public function test_review_without_an_order_is_unverified_and_ignores_forged_identity_fields(): void
    {
        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $anotherUser = User::factory()->create(['role' => 'visitor']);
        $dashboardUrl = route('dashboard.role', ['role' => 'visitor']);

        $this->actingAs($visitor)
            ->from($dashboardUrl)
            ->post(route('visitor.reviews.store'), [
                'cafe_id' => $cafe->id,
                'user_id' => $anotherUser->id,
                'rating' => 4,
                'content' => 'Tempat nyaman untuk bekerja.',
                'verified' => true,
            ])
            ->assertRedirect($dashboardUrl);

        $this->assertDatabaseHas('reviews', [
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'order_id' => null,
            'verified' => false,
        ]);
        $this->assertDatabaseMissing('reviews', [
            'user_id' => $anotherUser->id,
        ]);
    }

    #[DataProvider('unqualifiedOrderScenarios')]
    public function test_order_that_fails_a_verification_condition_creates_an_unverified_review(string $scenario): void
    {
        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $orderCafe = $scenario === 'different_cafe' ? Cafe::factory()->create() : $cafe;
        $orderOwner = $scenario === 'another_user'
            ? User::factory()->create(['role' => 'visitor'])
            : $visitor;
        $orderStatus = $scenario === 'incomplete_order' ? 'pending' : 'completed';
        $paymentStatus = $scenario === 'unpaid_order' ? 'pending' : 'paid';
        $orderId = $this->createOrder($orderCafe, $orderOwner, $orderStatus);
        $this->createPayment($orderId, $paymentStatus);
        $dashboardUrl = route('dashboard.role', ['role' => 'visitor']);

        $this->actingAs($visitor)
            ->from($dashboardUrl)
            ->post(route('visitor.reviews.store'), [
                'cafe_id' => $cafe->id,
                'order_id' => $orderId,
                'rating' => 3,
                'content' => 'Pengalaman cukup baik.',
            ])
            ->assertRedirect($dashboardUrl);

        $this->assertDatabaseHas('reviews', [
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'order_id' => null,
            'verified' => false,
        ]);
    }

    public function test_order_already_used_for_a_review_is_rejected_without_creating_another_review(): void
    {
        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $orderId = $this->createOrder($cafe, $visitor);
        $this->createPayment($orderId, 'paid');
        $dashboardUrl = route('dashboard.role', ['role' => 'visitor']);
        $payload = [
            'cafe_id' => $cafe->id,
            'order_id' => $orderId,
            'rating' => 5,
            'content' => 'Pesanan ini sudah pernah diulas.',
        ];

        $this->actingAs($visitor)
            ->from($dashboardUrl)
            ->post(route('visitor.reviews.store'), $payload)
            ->assertRedirect($dashboardUrl);

        $this->actingAs($visitor)
            ->from($dashboardUrl)
            ->post(route('visitor.reviews.store'), $payload)
            ->assertRedirect($dashboardUrl)
            ->assertSessionHasErrors('order_id');

        $this->assertDatabaseCount('reviews', 1);
    }

    public function test_duplicate_order_is_rejected_even_when_database_uniqueness_differs_by_driver(): void
    {
        $canDropUniqueIndex = config('database.default') === 'sqlite';
        if ($canDropUniqueIndex) {
            Schema::table('reviews', function (Blueprint $table): void {
                $table->dropUnique('reviews_order_id_unique');
            });
        }

        try {
            $cafe = Cafe::factory()->create();
            $visitor = User::factory()->create(['role' => 'visitor']);
            $orderId = $this->createOrder($cafe, $visitor);
            $this->createPayment($orderId, 'paid');
            $dashboardUrl = route('dashboard.role', ['role' => 'visitor']);
            $payload = [
                'cafe_id' => $cafe->id,
                'order_id' => $orderId,
                'rating' => 5,
                'content' => 'Ulasan pesanan yang sudah terpakai.',
            ];

            $this->actingAs($visitor)
                ->from($dashboardUrl)
                ->post(route('visitor.reviews.store'), $payload)
                ->assertRedirect($dashboardUrl);

            $this->actingAs($visitor)
                ->from($dashboardUrl)
                ->post(route('visitor.reviews.store'), $payload)
                ->assertRedirect($dashboardUrl)
                ->assertSessionHasErrors('order_id');

            $this->assertDatabaseCount('reviews', 1);
        } finally {
            if ($canDropUniqueIndex) {
                Schema::table('reviews', function (Blueprint $table): void {
                    $table->unique('order_id', 'reviews_order_id_unique');
                });
            }
        }
    }

    public function test_completed_order_eligibility_is_paginated_and_includes_orders_beyond_the_first_history_page(): void
    {
        $cafe = Cafe::factory()->create();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $olderOrderId = null;

        for ($index = 0; $index < 16; $index++) {
            $orderedAt = now()->subDays(16 - $index)->toDateTimeString();
            $orderId = $this->createOrder($cafe, $visitor, 'completed', $orderedAt);
            $this->createPayment($orderId, 'paid');
            if ($index === 0) {
                $olderOrderId = $orderId;
            }
        }

        $this->actingAs($visitor)
            ->getJson(route('visitor.reviews.eligible-orders', ['cafe_id' => $cafe->id, 'page' => 2]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $olderOrderId)
            ->assertJsonMissingPath('data.0.user_id')
            ->assertJsonMissingPath('data.0.cafe_id');

        $this->from(route('dashboard.role', ['role' => 'visitor']))
            ->post(route('visitor.reviews.store'), [
                'cafe_id' => $cafe->id,
                'order_id' => $olderOrderId,
                'rating' => 5,
                'content' => 'Pesanan lama tetap dapat dipakai untuk ulasan.',
            ])
            ->assertRedirect(route('dashboard.role', ['role' => 'visitor']));

        $this->assertDatabaseHas('reviews', [
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'order_id' => $olderOrderId,
            'verified' => true,
        ]);
    }

    public function test_review_cafe_lookup_is_paginated_and_rejects_non_visitor_roles(): void
    {
        $cafes = Cafe::factory()->count(16)->create();
        $visitor = User::factory()->create(['role' => 'visitor']);

        $this->actingAs($visitor)
            ->getJson(route('visitor.reviews.eligible-cafes', ['page' => 1]))
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('per_page', 15)
            ->assertJsonMissingPath('data.0.owner_id');
        $expectedPageTwoId = DB::table('cafes')->whereNull('archived_at')->whereNull('suspended_at')
            ->where('verification_status', 'approved')->orderBy('name')->orderBy('id')->skip(15)->value('id');
        $this->getJson(route('visitor.reviews.eligible-cafes', ['page' => 2]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expectedPageTwoId);

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->getJson(route('visitor.reviews.eligible-cafes'))->assertForbidden();
    }

    #[DataProvider('nonVisitorRoles')]
    public function test_non_visitors_cannot_submit_visitor_reviews(string $role): void
    {
        $cafe = Cafe::factory()->create();
        $user = User::factory()->create([
            'role' => $role,
            'cashier_pin' => $role === 'cashier' ? Hash::make('738291') : null,
        ]);

        ($role === 'admin' ? $this->actingAsAdmin($user) : $this->actingAsWithCashierSession($user))
            ->post(route('visitor.reviews.store'), [
                'cafe_id' => $cafe->id,
                'rating' => 5,
                'content' => 'Ulasan dari role yang tidak diizinkan.',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('reviews', 0);
    }

    public static function unqualifiedOrderScenarios(): array
    {
        return [
            'owned by another user' => ['another_user'],
            'belongs to another cafe' => ['different_cafe'],
            'order not completed' => ['incomplete_order'],
            'payment not paid' => ['unpaid_order'],
        ];
    }

    public static function nonVisitorRoles(): array
    {
        return [
            'owner' => ['owner'],
            'cashier' => ['cashier'],
            'admin' => ['admin'],
        ];
    }

    private function createOrder(Cafe $cafe, User $visitor, string $status = 'completed', ?string $orderedAt = null): int
    {
        return DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id,
            'user_id' => $visitor->id,
            'order_code' => 'REVIEW-SUBMISSION-'.Str::uuid(),
            'order_type' => 'dine-in',
            'status' => $status,
            'subtotal' => 1000,
            'total_amount' => 1000,
            'ordered_at' => $orderedAt ?? now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createPayment(int $orderId, string $status): void
    {
        DB::table('payments')->insert([
            'order_id' => $orderId,
            'method' => 'qris',
            'status' => $status,
            'amount' => 1000,
            'paid_at' => $status === 'paid' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
