<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('cafes', function (Blueprint $table): void {
            $table->foreignId('owner_id')->nullable();
            $table->unique('owner_id', 'cafes_owner_id_unique');
            $table->foreign('owner_id', 'cafes_owner_id_foreign')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('cafe_id')->nullable();
            $table->index('cafe_id', 'users_cafe_id_index');
            $table->foreign('cafe_id', 'users_cafe_id_foreign')
                ->references('id')
                ->on('cafes')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign('users_cafe_id_foreign');
            $table->dropIndex('users_cafe_id_index');
            $table->dropColumn('cafe_id');
        });

        Schema::table('cafes', function (Blueprint $table): void {
            $table->dropForeign('cafes_owner_id_foreign');
            $table->dropUnique('cafes_owner_id_unique');
            $table->dropColumn('owner_id');
        });
    }
};
