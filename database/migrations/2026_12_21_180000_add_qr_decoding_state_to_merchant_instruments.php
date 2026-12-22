<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchant_qris_instruments', function (Blueprint $table): void {
            $table->string('qr_decoding_status', 24)->default('pending');
            $table->timestamp('qr_decoded_at')->nullable();
            $table->string('qr_decoder_version', 24)->nullable();
            $table->index(['cafe_id', 'qr_decoding_status'], 'merchant_qris_decode_status_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('merchant_qris_instruments')
            && DB::table('merchant_qris_instruments')->where(function ($query): void {
                $query->where('qr_decoding_status', '!=', 'pending')
                    ->orWhereNotNull('qr_decoded_at')
                    ->orWhereNotNull('qr_decoder_version')
                    ->orWhereNotNull('payload_sha256');
            })->exists()) {
            throw new RuntimeException('Decoded merchant QR instrument history exists; refusing destructive rollback.');
        }

        Schema::table('merchant_qris_instruments', function (Blueprint $table): void {
            $table->dropIndex('merchant_qris_decode_status_index');
            $table->dropColumn(['qr_decoding_status', 'qr_decoded_at', 'qr_decoder_version']);
        });
    }
};
