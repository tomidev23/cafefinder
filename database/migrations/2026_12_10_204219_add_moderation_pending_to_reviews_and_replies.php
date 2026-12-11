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
        Schema::table('reviews', function (Blueprint $table) {
            $table->timestamp('moderation_pending_at')->nullable();
        });

        Schema::table('review_replies', function (Blueprint $table) {
            $table->timestamp('moderation_pending_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('reviews')->whereNotNull('moderation_pending_at')->exists()
            || DB::table('review_replies')->whereNotNull('moderation_pending_at')->exists()) {
            throw new RuntimeException('Selesaikan moderasi teks anonim sebelum rollback migration ini.');
        }

        Schema::table('review_replies', function (Blueprint $table) {
            $table->dropColumn('moderation_pending_at');
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn('moderation_pending_at');
        });
    }
};
