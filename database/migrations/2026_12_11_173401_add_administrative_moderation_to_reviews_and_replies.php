<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table): void {
            $table->timestamp('admin_hidden_at')->nullable();
            $table->string('admin_hidden_reason_code', 64)->nullable();
            $table->index(['cafe_id', 'admin_hidden_at'], 'reviews_cafe_admin_hidden_index');
        });

        Schema::table('review_replies', function (Blueprint $table): void {
            $table->timestamp('admin_hidden_at')->nullable();
            $table->string('admin_hidden_reason_code', 64)->nullable();
            $table->index(['review_id', 'admin_hidden_at'], 'review_replies_review_admin_hidden_index');
        });

        $this->reconcileCafeRatings();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('reviews')->whereNotNull('admin_hidden_at')->exists()
            || DB::table('review_replies')->whereNotNull('admin_hidden_at')->exists()) {
            throw new RuntimeException('Restore all administratively hidden reviews and replies before rolling back this migration.');
        }

        if (! collect(Schema::getIndexes('review_replies'))->contains(fn (array $index): bool => $index['columns'] === ['review_id'])) {
            Schema::table('review_replies', function (Blueprint $table): void {
                $table->index('review_id', 'review_replies_review_id_foreign');
            });
        }

        if (! collect(Schema::getIndexes('reviews'))->contains(fn (array $index): bool => $index['columns'] === ['cafe_id'])) {
            Schema::table('reviews', function (Blueprint $table): void {
                $table->index('cafe_id', 'reviews_cafe_id_foreign');
            });
        }

        Schema::table('review_replies', function (Blueprint $table): void {
            $table->dropIndex('review_replies_review_admin_hidden_index');
            $table->dropColumn(['admin_hidden_reason_code', 'admin_hidden_at']);
        });

        Schema::table('reviews', function (Blueprint $table): void {
            $table->dropIndex('reviews_cafe_admin_hidden_index');
            $table->dropColumn(['admin_hidden_reason_code', 'admin_hidden_at']);
        });

        $this->reconcileCafeRatings();
    }

    private function reconcileCafeRatings(): void
    {
        DB::table('cafes')->select('id')->orderBy('id')->chunkById(100, function ($cafes): void {
            foreach ($cafes as $cafe) {
                $stats = DB::table('reviews')->where('cafe_id', $cafe->id)
                    ->whereNull('moderation_pending_at')
                    ->when(Schema::hasColumn('reviews', 'admin_hidden_at'), fn ($query) => $query->whereNull('admin_hidden_at'))
                    ->selectRaw('COUNT(*) as total, AVG(rating) as average_rating')->first();

                DB::table('cafes')->where('id', $cafe->id)->update([
                    'reviews_count' => (int) ($stats->total ?? 0),
                    'rating' => (int) ($stats->total ?? 0) > 0 ? round((float) $stats->average_rating, 1) : 0,
                ]);
            }
        });
    }
};
