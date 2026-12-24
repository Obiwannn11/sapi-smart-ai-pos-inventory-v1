<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dari mana potongan sebuah baris berasal ([BL-116] butir 3).
     *
     * `discount_rule_id` sendirian tidak cukup: ia `nullOnDelete`, jadi baris
     * milik aturan yang SUDAH DIHAPUS berbentuk sama persis dengan harga khusus
     * yang diketik owner di atas batas untung — keduanya tanpa aturan, beralasan,
     * dan tanpa penyetuju. Yang membedakannya hanya diketahui saat penjualan
     * terjadi, maka ia dibekukan di barisnya.
     *
     * NULL = tidak ada potongan, atau asalnya memang tidak pernah tercatat.
     */
    public function up(): void
    {
        Schema::table('transaction_items', function (Blueprint $table) {
            $table->string('discount_source', 20)->nullable()->after('discount_rule_id');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_items', function (Blueprint $table) {
            $table->dropColumn('discount_source');
        });
    }
};
