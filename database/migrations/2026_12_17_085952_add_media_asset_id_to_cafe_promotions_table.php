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
        Schema::table('cafe_promotions', function (Blueprint $table) {
            $table->ulid('media_asset_id')->nullable();
            $table->index(['cafe_id', 'media_asset_id'], 'cafe_promotions_cafe_media_asset_index');
            $table->foreign(['cafe_id', 'media_asset_id'], 'cafe_promotions_media_asset_tenant_foreign')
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
        if (Schema::hasTable('cafe_promotions')
            && Schema::hasColumn('cafe_promotions', 'media_asset_id')
            && DB::table('cafe_promotions')->whereNotNull('media_asset_id')->exists()) {
            throw new RuntimeException('Promotion media references exist; refusing to drop the media relationship.');
        }

        if (Schema::hasTable('media_assets')
            && DB::table('media_assets')->where('purpose', 'promotion')->exists()) {
            throw new RuntimeException('Promotion media history exists; refusing to drop the media relationship.');
        }

        Schema::table('cafe_promotions', function (Blueprint $table): void {
            if (DB::getDriverName() === 'sqlite') {
                $table->dropForeign(['cafe_id', 'media_asset_id']);
            } else {
                $table->dropForeign('cafe_promotions_media_asset_tenant_foreign');
            }

            $table->dropIndex('cafe_promotions_cafe_media_asset_index');
            $table->dropColumn('media_asset_id');
        });
    }
};
