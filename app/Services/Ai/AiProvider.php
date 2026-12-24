<?php

namespace App\Services\Ai;

interface AiProvider
{
    /**
     * Panggil LLM dengan system prompt, konteks agregat, dan pertanyaan user.
     *
     * @param  array<string, mixed>  $context  Data agregat (bukan PII) dari AiContextService
     */
    public function generate(string $systemPrompt, array $context, string $userPrompt): AiResult;

    /**
     * Baca lampiran dan kembalikan JSON sesuai skema, bukan prosa ([BL-106]).
     *
     * Skemanya JSON Schema biasa dengan irisan yang diterima keempat provider:
     * tiap objek ber-`additionalProperties: false`, semua properti `required`,
     * dan nilai yang boleh kosong ditulis `['string', 'null']`. Batas angka dan
     * panjang TIDAK ditaruh di skema (Anthropic menolaknya); itu diperiksa di
     * sisi kita sesudah balasan tiba.
     *
     * @param  list<AiAttachment>  $attachments
     * @param  array<string, mixed>  $schema
     *
     * @throws \RuntimeException panggilan gagal, balasan terpotong atau ditolak, atau bukan objek JSON
     */
    public function extract(string $systemPrompt, string $userPrompt, array $attachments, array $schema): AiResult;
}
