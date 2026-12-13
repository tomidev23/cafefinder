<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class ReviewModerationConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    public function test_two_administrators_moderating_the_same_review_create_one_audit_transition(): void
    {
        $this->requireMariaDb();
        $firstAdmin = User::factory()->create(['role' => 'admin']);
        $secondAdmin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['rating' => 5, 'reviews_count' => 1]);
        $reviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'rating' => 5,
            'content' => 'Concurrent moderation review', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $moderate = fn (User $admin): int => $this->actingAsAdmin($admin)
            ->patch(route('admin.reviews.hide', $reviewId), ['reason_code' => 'spam', 'current_password' => 'password'])->status();
        $statuses = $this->race(fn (): int => $moderate($firstAdmin), fn (): int => $moderate($secondAdmin));
        sort($statuses);

        $this->assertSame([302, 302], $statuses);
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'review.hidden')->count());
        $this->assertNotNull(DB::table('reviews')->where('id', $reviewId)->value('admin_hidden_at'));
        $this->assertSame(0, (int) DB::table('cafes')->where('id', $cafe->id)->value('reviews_count'));
        $this->assertContains(302, $statuses);
    }

    public function test_moderation_racing_with_anonymization_preserves_both_privacy_and_admin_holds(): void
    {
        $this->requireMariaDb();
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['rating' => 4, 'reviews_count' => 1]);
        $reviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'rating' => 4,
            'content' => 'Potentially identifying visitor text', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $moderate = fn (): int => $this->actingAsAdmin($admin)
            ->patch(route('admin.reviews.hide', $reviewId), ['reason_code' => 'personal_information', 'current_password' => 'password'])->status();
        $anonymize = fn (): int => $this->actingAs($visitor)
            ->delete(route('profile.destroy'), ['password' => 'password'])->status();
        $statuses = $this->race($moderate, $anonymize);
        sort($statuses);

        $this->assertSame([302, 302], $statuses);
        $review = DB::table('reviews')->where('id', $reviewId)->first();
        $this->assertNotNull($review->moderation_pending_at);
        $this->assertNotNull($review->admin_hidden_at);
        $this->assertSame(0, (int) DB::table('cafes')->where('id', $cafe->id)->value('reviews_count'));
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'review.hidden')->count());
        $this->assertContains(302, $statuses);
    }

    public function test_new_review_racing_with_moderation_keeps_cached_rating_consistent(): void
    {
        $this->requireMariaDb();
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $firstVisitor = User::factory()->create(['role' => 'visitor']);
        $secondVisitor = User::factory()->create(['role' => 'visitor']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['rating' => 5, 'reviews_count' => 1]);
        $reviewId = DB::table('reviews')->insertGetId([
            'cafe_id' => $cafe->id, 'user_id' => $firstVisitor->id, 'rating' => 5,
            'content' => 'Review that is being moderated', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $moderate = fn (): int => $this->actingAsAdmin($admin)
            ->patch(route('admin.reviews.hide', $reviewId), ['reason_code' => 'spam', 'current_password' => 'password'])->status();
        $createReview = fn (): int => $this->actingAs($secondVisitor)->post(route('visitor.reviews.store'), [
            'cafe_id' => $cafe->id, 'rating' => 3, 'content' => 'A newly submitted visitor review',
        ])->status();
        $statuses = $this->race($moderate, $createReview);
        sort($statuses);

        $this->assertSame([302, 302], $statuses);
        $this->assertNotNull(DB::table('reviews')->where('id', $reviewId)->value('admin_hidden_at'));
        $this->assertSame(1, DB::table('reviews')->where('cafe_id', $cafe->id)->whereNull('admin_hidden_at')->whereNull('moderation_pending_at')->count());
        $this->assertSame(1, (int) DB::table('cafes')->where('id', $cafe->id)->value('reviews_count'));
        $this->assertEquals('3.0', (string) DB::table('cafes')->where('id', $cafe->id)->value('rating'));
        $this->assertContains(302, $statuses);
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }
    }

    /** @return array{int, int} */
    private function race(callable $first, callable $second): array
    {
        DB::disconnect();
        $paths = [tempnam(sys_get_temp_dir(), 'review-race-'), tempnam(sys_get_temp_dir(), 'review-race-')];
        $children = [];

        foreach ([$first, $second] as $index => $operation) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                DB::disconnect();

                try {
                    usleep(50000);
                    file_put_contents($paths[$index], (string) $operation());
                } catch (Throwable $exception) {
                    file_put_contents($paths[$index], $exception::class.': '.$exception->getMessage());
                }

                exit(0);
            }

            $children[] = $pid;
        }

        $this->waitForConcurrencyChildren($children);

        DB::disconnect();
        $results = array_map('file_get_contents', $paths);

        foreach ($paths as $path) {
            unlink($path);
        }

        $this->assertTrue(ctype_digit($results[0]), $results[0]);
        $this->assertTrue(ctype_digit($results[1]), $results[1]);

        return [(int) $results[0], (int) $results[1]];
    }
}
