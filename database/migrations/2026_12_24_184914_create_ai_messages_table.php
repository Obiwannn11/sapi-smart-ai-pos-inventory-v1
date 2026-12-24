<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Satu pesan dalam percakapan AI ([BL-106]).
     *
     * Panggilan yang gagal juga jadi baris, dengan `error` terisi: jejak yang
     * hanya memuat keberhasilan tidak bisa menjelaskan kenapa sebuah struk
     * tidak pernah melahirkan usulan.
     */
    public function up(): void
    {
        Schema::create('ai_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('ai_conversation_id')->constrained('ai_conversations')->cascadeOnDelete();

            $table->string('role'); // user | assistant

            // Untuk `assistant`: balasan mentah model, sebelum diurai jadi usulan.
            $table->longText('body')->nullable();
            $table->text('error')->nullable();

            $table->string('model')->nullable();
            $table->unsignedInteger('tokens_used')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_messages');
    }
};
