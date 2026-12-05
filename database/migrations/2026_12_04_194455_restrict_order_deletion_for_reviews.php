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
        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite cannot alter an existing foreign key's delete action.
            return;
        }

        Schema::table('reviews', function (Blueprint $table): void {
            $table->dropForeign('reviews_order_id_foreign');
        });

        Schema::table('reviews', function (Blueprint $table): void {
            $table->foreign('order_id', 'reviews_order_id_foreign')
                ->references('id')
                ->on('orders')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('reviews', function (Blueprint $table): void {
            $table->dropForeign('reviews_order_id_foreign');
        });

        Schema::table('reviews', function (Blueprint $table): void {
            $table->foreign('order_id', 'reviews_order_id_foreign')
                ->references('id')
                ->on('orders')
                ->nullOnDelete();
        });
    }
};
