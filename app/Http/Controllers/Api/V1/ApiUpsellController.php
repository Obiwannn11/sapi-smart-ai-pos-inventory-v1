<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\UpsellEvent;
use App\Services\Upsell\UpsellIndexBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Saran upsell untuk jalur self-order.
 *
 * Permukaan ini justru lebih mudah daripada POS: tak ada kasir yang harus
 * mengucapkan tawaran, tak ada antrean yang melambat, dan penerimaan/penolakan
 * terekam dengan sendirinya lewat `upsell_events` di POST /orders.
 *
 * Berbeda dari POS, di sini keranjangnya dikirim langsung — jadi yang
 * dikembalikan sudah berupa daftar datar terurut, bukan indeks penuh.
 */
class ApiUpsellController extends Controller
{
    public function __construct(
        private UpsellIndexBuilder $upsellIndexBuilder
    ) {}

    public function suggestions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'variant_ids' => 'required|array|min:1|max:50',
            'variant_ids.*' => 'required|integer',

            // Jawaban pelanggan atas saran sebelumnya di keranjang ini. Opsional:
            // klien yang tidak mengirimnya mendapat perilaku lama ([BL-114]).
            ...$this->answerRules('accepted'),
            ...$this->answerRules('rejected'),
        ]);

        $tenant = $request->user()?->tenant;

        if (! $tenant) {
            return response()->json(['message' => 'Tenant tidak ditemukan.'], 403);
        }

        $variantIds = array_map('intval', $validated['variant_ids']);

        return response()->json([
            'success' => true,
            'suggestions' => $this->upsellIndexBuilder->forCart(
                $tenant,
                $variantIds,
                $this->answers($validated['accepted'] ?? []),
                $this->answers($validated['rejected'] ?? []),
            ),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function answerRules(string $field): array
    {
        return [
            $field => 'nullable|array|max:20',
            "{$field}.*.type" => 'required|string|in:'.implode(',', UpsellEvent::types()),
            "{$field}.*.trigger_variant_id" => 'nullable|integer',
            "{$field}.*.suggested_variant_id" => 'nullable|integer',
            "{$field}.*.suggested_modifier_id" => 'nullable|integer',
        ];
    }

    /**
     * Aturan `integer` meloloskan "12" sebagai string, sedangkan pencocokan
     * dengan isi keranjang memakai perbandingan ketat.
     *
     * @param  array<int, array<string, mixed>>  $answers
     * @return list<array{type: string, trigger_variant_id: ?int, suggested_variant_id: ?int, suggested_modifier_id: ?int}>
     */
    private function answers(array $answers): array
    {
        $toId = fn (mixed $id): ?int => $id === null ? null : (int) $id;

        return array_values(array_map(fn (array $answer) => [
            'type' => $answer['type'],
            'trigger_variant_id' => $toId($answer['trigger_variant_id'] ?? null),
            'suggested_variant_id' => $toId($answer['suggested_variant_id'] ?? null),
            'suggested_modifier_id' => $toId($answer['suggested_modifier_id'] ?? null),
        ], $answers));
    }
}
