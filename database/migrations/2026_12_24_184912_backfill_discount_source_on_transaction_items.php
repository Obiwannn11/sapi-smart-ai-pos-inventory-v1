<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Isi asal potongan untuk baris lama, HANYA yang bisa dibuktikan dari
     * kolomnya sendiri: yang masih menunjuk aturan, dan yang membawa penyetuju
     * di bawah batas untung (hanya harga khusus owner yang bisa membawanya).
     *
     * Sisanya dibiarkan NULL. Ia bisa milik aturan yang sudah dihapus atau
     * harga khusus, dan menebaknya berarti mengarang riwayat.
     */
    public function up(): void
    {
        DB::table('transaction_items')
            ->whereNull('discount_source')
            ->where('discount_amount', '>', 0)
            ->whereNotNull('discount_rule_id')
            ->update(['discount_source' => 'rule']);

        DB::table('transaction_items')
            ->whereNull('discount_source')
            ->where('discount_amount', '>', 0)
            ->whereNotNull('below_floor_approved_by')
            ->update(['discount_source' => 'owner_price']);
    }

    /** Kolomnya sendiri dibuang migrasi sebelumnya; tidak ada yang perlu dipulihkan. */
    public function down(): void {}
};
