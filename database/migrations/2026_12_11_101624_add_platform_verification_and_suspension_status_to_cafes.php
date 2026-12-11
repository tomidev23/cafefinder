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
        Schema::table('cafes', function (Blueprint $table): void {
            $table->string('verification_status', 20)->default('pending');
            $table->timestamp('suspended_at')->nullable();
            $table->index(['verification_status', 'created_at'], 'cafes_verification_created_index');
            $table->index('suspended_at');
        });

        DB::table('cafes')->update(['verification_status' => 'approved']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cafes', function (Blueprint $table): void {
            $table->dropIndex('cafes_verification_created_index');
            $table->dropIndex(['suspended_at']);
            $table->dropColumn(['verification_status', 'suspended_at']);
        });
    }
};
