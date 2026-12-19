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
        Schema::create('media_asset_variants', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('cafe_id');
            $table->ulid('media_asset_id');
            $table->string('variant_type', 24);
            $table->string('disk', 64);
            $table->string('object_key', 512);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->string('status', 16)->default('ready');
            $table->timestamps();

            $table->foreign(['cafe_id', 'media_asset_id'], 'media_variants_tenant_asset_foreign')
                ->references(['cafe_id', 'id'])
                ->on('media_assets')
                ->restrictOnDelete();
            $table->unique(['media_asset_id', 'variant_type'], 'media_variants_asset_type_unique');
            $table->unique(['disk', 'object_key'], 'media_variants_disk_object_unique');
            $table->index(['cafe_id', 'media_asset_id', 'status'], 'media_variants_tenant_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('media_asset_variants') && DB::table('media_asset_variants')->exists()) {
            throw new RuntimeException('Media variants exist; refusing to drop responsive media history.');
        }

        Schema::dropIfExists('media_asset_variants');
    }
};
