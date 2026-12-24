<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Baris yang dipotong paket menunjuk aturannya DAN baris pemicunya, supaya
     * "potongan Rp 3.000 ini dari paket apa" selalu bisa dijawab ([BL-103]).
     *
     * `bundle_label` dibekukan seperti `discount_reason`: ia teks yang tercetak
     * di struk, dan nama produk boleh berubah sesudahnya.
     */
    public function up(): void
    {
        Schema::table('transaction_items', function (Blueprint $table) {
            $table->foreignId('bundle_rule_id')->nullable()->constrained('bundle_rules')->nullOnDelete();
            $table->foreignId('bundle_trigger_item_id')->nullable()->constrained('transaction_items')->nullOnDelete();
            $table->string('bundle_label')->nullable();
        });

        Schema::table('transactions', function (Blueprint $table) {
            // Alasan spesifik di balik `needs_review` yang tidak bisa
            // direkonstruksi belakangan dari katalog.
            $table->json('sync_review_reasons')->nullable()->after('sync_status');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bundle_rule_id');
            $table->dropConstrainedForeignId('bundle_trigger_item_id');
            $table->dropColumn('bundle_label');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('sync_review_reasons');
        });
    }
};
