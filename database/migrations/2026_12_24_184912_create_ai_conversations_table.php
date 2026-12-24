<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Satu percakapan = satu lampiran yang diminta dibaca, beserta balasannya
     * ([BL-106]).
     *
     * Berdiri di samping `ai_analyses`, bukan menggantikannya: analisis adalah
     * satu prompt dan satu prosa, sedangkan percakapan membawa lampiran dan
     * melahirkan usulan yang nasibnya dicatat.
     */
    public function up(): void
    {
        Schema::create('ai_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();

            // nullOnDelete: menghapus karyawan tidak boleh ikut menghapus asal-usul
            // data yang sudah tertulis.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('purpose'); // kunci ProposalType, mis. restock
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_conversations');
    }
};
