<?php

namespace App\Services\Ai\Proposals;

/**
 * Satu jenis perubahan yang boleh diusulkan AI ([BL-106]).
 *
 * Sengaja tidak punya cara menulis ke basis data: AI mengusulkan, manusia yang
 * menjadikannya nyata, dan yang menulis tetap service yang sudah ada — lihat
 * `AiProposalService::accept()`.
 */
interface ProposalType
{
    /** Kunci yang disimpan di `ai_proposals.type` dan `ai_conversations.purpose`. */
    public function key(): string;

    public function systemPrompt(): string;

    /**
     * Properti JSON Schema untuk SATU perubahan; semuanya dianggap `required`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function properties(): array;

    /**
     * Aturan validasi Laravel per properti, dipakai dua kali: pada balasan
     * model, dan pada isi yang akhirnya disetujui manusia.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array;
}
