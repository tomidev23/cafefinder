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
        Schema::table('menu_items', function (Blueprint $table): void {
            $table->ulid('image_media_id')->nullable();
            $table->index(['cafe_id', 'image_media_id'], 'menu_items_cafe_image_media_index');
            $table->foreign(['cafe_id', 'image_media_id'], 'menu_items_image_media_tenant_foreign')
                ->references(['cafe_id', 'id'])
                ->on('media_assets')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('menu_items')
            && Schema::hasColumn('menu_items', 'image_media_id')
            && DB::table('menu_items')->whereNotNull('image_media_id')->exists()) {
            throw new RuntimeException('Menu image references exist; refusing to drop the media relationship.');
        }

        if (Schema::hasTable('media_assets')
            && DB::table('media_assets')->where('purpose', 'menu_item')->exists()) {
            throw new RuntimeException('Menu media history exists; refusing to drop the media relationship.');
        }

        Schema::table('menu_items', function (Blueprint $table): void {
            $table->dropForeign('menu_items_image_media_tenant_foreign');
            $table->dropIndex('menu_items_cafe_image_media_index');
            $table->dropColumn('image_media_id');
        });
    }
};
