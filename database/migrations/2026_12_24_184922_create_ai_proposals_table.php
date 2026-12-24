<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Satu baris = satu perubahan yang diusulkan AI, beserta nasibnya ([BL-106]).
     *
     * Butirnya perubahan, bukan struk: satu struk berisi lima barang melahirkan
     * lima usulan, karena manusia memutuskan masing-masing sendiri dan yang
     * tertulis pun lima mutasi. Digabung, satu baris salah baca akan menghapus
     * empat yang benar dari hitungan "seberapa sering AI-nya benar".
     *
     * Tabelnya lahir SEBELUM permukaannya, sama seperti `upsell_events` dan
     * `expired_stock_records`: pencatatan yang ditambal belakangan kehilangan
     * periode awalnya.
     */
    public function up(): void
    {
        Schema::create('ai_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();

            // Pesan `assistant` yang melahirkannya; fotonya ada di pesan `user`
            // pada percakapan yang sama.
            $table->foreignId('ai_message_id')->constrained('ai_messages')->cascadeOnDelete();

            $table->string('type'); // kunci ProposalType, mis. restock
            $table->string('status')->default('pending'); // pending | applied | edited | rejected

            // `payload` adalah usulan ASLI dan tidak pernah ditimpa; yang akhirnya
            // disetujui manusia ada di `applied_payload`. Selisih keduanya adalah
            // letak salah bacanya.
            $table->json('payload');
            $table->json('applied_payload')->nullable();
            $table->text('note')->nullable(); // catatan otomatis dari AI

            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();

            // Baris yang akhirnya tertulis, mis. StockMovement. Ditaruh di sini dan
            // bukan sebagai kolom di tiap tabel sasaran: satu tautan ini terbaca
            // dua arah, dan jenis usulan berikutnya tidak menuntut migrasi baru.
            $table->nullableMorphs('subject');

            $table->timestamps();

            $table->index(['tenant_id', 'type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_proposals');
    }
};
