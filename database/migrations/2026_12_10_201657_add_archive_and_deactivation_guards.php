<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->timestamp('deactivated_at')->nullable()->index());
        Schema::table('cafes', fn (Blueprint $table) => $table->timestamp('archived_at')->nullable()->index());
        Schema::table('menu_items', fn (Blueprint $table) => $table->timestamp('archived_at')->nullable()->index());

        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $this->foreignKeys('restrict');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->foreignKeys('cascade');
        }

        Schema::table('menu_items', function (Blueprint $table): void {
            $table->dropIndex(['archived_at']);
            $table->dropColumn('archived_at');
        });
        Schema::table('cafes', function (Blueprint $table): void {
            $table->dropIndex(['archived_at']);
            $table->dropColumn('archived_at');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['deactivated_at']);
            $table->dropColumn('deactivated_at');
        });
    }

    private function foreignKeys(string $action): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['cafe_id']);
            $table->dropForeign(['pos_session_id']);
        });
        Schema::table('pos_sessions', fn (Blueprint $table) => $table->dropForeign(['cafe_id']));
        Schema::table('payments', fn (Blueprint $table) => $table->dropForeign(['order_id']));

        Schema::table('orders', function (Blueprint $table) use ($action): void {
            $cafe = $table->foreign('cafe_id')->references('id')->on('cafes');
            $session = $table->foreign('pos_session_id')->references('id')->on('pos_sessions');
            $action === 'restrict' ? $cafe->restrictOnDelete() : $cafe->cascadeOnDelete();
            $action === 'restrict' ? $session->restrictOnDelete() : $session->nullOnDelete();
        });
        Schema::table('pos_sessions', function (Blueprint $table) use ($action): void {
            $foreign = $table->foreign('cafe_id')->references('id')->on('cafes');
            $action === 'restrict' ? $foreign->restrictOnDelete() : $foreign->cascadeOnDelete();
        });
        Schema::table('payments', function (Blueprint $table) use ($action): void {
            $foreign = $table->foreign('order_id')->references('id')->on('orders');
            $action === 'restrict' ? $foreign->restrictOnDelete() : $foreign->cascadeOnDelete();
        });
    }
};
