<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Paket bundling berdiskon ([BL-103] butir 2c): "kalau beli X, harga X + Y
     * jadi sekian".
     *
     * Paket adalah ATURAN, bukan produk. Tidak ada barang "Paket" di katalog dan
     * tidak ada resep komponen: kedua barang tetap baris penjualannya
     * masing-masing, stoknya berkurang lewat jalur biasa, dan potongannya
     * menempel pada baris barang PASANGAN.
     */
    public function up(): void
    {
        Schema::create('bundle_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('trigger_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->foreignId('partner_variant_id')->constrained('product_variants')->cascadeOnDelete();

            // Harga KEDUA barang bersama-sama, atas harga dasar varian saja.
            // Modifier selalu ditambahkan di atasnya dengan harga penuh.
            $table->decimal('bundle_price', 12, 2);
            $table->string('note', 120);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(true);

            // Keadaan yang owner setujui saat menyimpan. Lantai yang naik
            // melewati `floor_at_approval` membatalkan izinnya sampai owner
            // mengonfirmasi ulang — lihat BundleService::evaluate().
            $table->decimal('floor_at_approval', 12, 2)->nullable();
            $table->decimal('partner_price_at_approval', 12, 2);
            $table->foreignId('below_floor_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('below_floor_approved_at')->nullable();

            $table->timestamps();

            // Penjualan offline yang datang sesudah paketnya dihapus masih harus
            // bisa dinilai terhadap riwayat harganya.
            $table->softDeletes();

            $table->index(['tenant_id', 'is_active']);
        });

        // Append-only. Harga paket yang sah kemarin harus masih bisa dibuktikan
        // hari ini, saat penjualan offline kemarin baru tersambung.
        Schema::create('bundle_rule_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('bundle_rule_id')->constrained('bundle_rules')->cascadeOnDelete();
            $table->foreignId('trigger_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->foreignId('partner_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->decimal('bundle_price', 12, 2);
            $table->string('note', 120);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('is_active');
            $table->decimal('floor_at_approval', 12, 2)->nullable();
            $table->decimal('partner_price_at_approval', 12, 2);
            $table->foreignId('below_floor_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('below_floor_approved_at')->nullable();
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('effective_from');
            $table->dateTime('effective_until')->nullable();

            $table->index(['bundle_rule_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bundle_rule_versions');
        Schema::dropIfExists('bundle_rules');
    }
};
