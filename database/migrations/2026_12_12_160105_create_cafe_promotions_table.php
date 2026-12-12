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
        Schema::create('cafe_promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cafe_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->string('media_path', 500)->nullable();
            $table->foreignId('destination_menu_item_id')->nullable()
                ->constrained('menu_items')->restrictOnDelete();
            $table->string('status', 16)->default('draft');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->string('pause_reason_code', 64)->nullable();
            $table->timestamps();

            $table->index(['cafe_id', 'status', 'starts_at', 'ends_at'], 'cafe_promotions_cafe_state_schedule_idx');
            $table->index(['status', 'starts_at', 'ends_at'], 'cafe_promotions_state_schedule_idx');
            $table->index('created_by', 'cafe_promotions_created_by_idx');
            $table->index('destination_menu_item_id', 'cafe_promotions_menu_item_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('cafe_promotions') && DB::table('cafe_promotions')->exists()) {
            throw new RuntimeException('cafe_promotions contains historical records; refusing destructive rollback.');
        }

        Schema::dropIfExists('cafe_promotions');
    }
};
