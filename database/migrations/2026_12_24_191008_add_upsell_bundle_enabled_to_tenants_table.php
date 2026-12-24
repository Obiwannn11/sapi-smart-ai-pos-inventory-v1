<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Saklar kartu paket di strip kasir ([BL-099], [BL-103]).
     *
     * Bawaannya hidup: kartunya tidak pernah muncul sebelum owner menulis
     * paketnya sendiri, jadi tidak ada yang menyala tanpa diminta. Yang
     * dimatikan hanya KARTUNYA; harga paket tetap berlaku karena isi keranjang.
     */
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('upsell_bundle_enabled')->default(true)->after('upsell_manual_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('upsell_bundle_enabled');
        });
    }
};
