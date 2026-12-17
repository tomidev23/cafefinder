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
        Schema::create('media_assets', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('cafe_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('purpose', 32);
            $table->string('disk', 64);
            $table->string('object_key', 255);
            $table->string('mime_type', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->string('status', 20)->default('ready');
            $table->timestamp('retired_at')->nullable();
            $table->ulid('replaced_by_id')->nullable();
            $table->timestamps();

            $table->unique(['disk', 'object_key'], 'media_assets_disk_key_unique');
            $table->unique(['cafe_id', 'id'], 'media_assets_cafe_id_id_unique');
            $table->index(['cafe_id', 'purpose', 'status'], 'media_assets_cafe_purpose_status_index');
            $table->foreign(['cafe_id', 'replaced_by_id'], 'media_assets_replacement_tenant_foreign')
                ->references(['cafe_id', 'id'])
                ->on('media_assets')
                ->restrictOnDelete();
        });

        Schema::table('cafes', function (Blueprint $table): void {
            $table->ulid('profile_media_id')->nullable();
            $table->index('profile_media_id', 'cafes_profile_media_id_index');
            $table->foreign(['id', 'profile_media_id'], 'cafes_profile_media_tenant_foreign')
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
        if (Schema::hasTable('media_assets') && DB::table('media_assets')->exists()) {
            throw new RuntimeException('Media asset history exists; refusing to drop media_assets during rollback.');
        }

        Schema::table('cafes', function (Blueprint $table): void {
            $table->dropForeign('cafes_profile_media_tenant_foreign');
            $table->dropIndex('cafes_profile_media_id_index');
            $table->dropColumn('profile_media_id');
        });

        Schema::dropIfExists('media_assets');
    }
};
