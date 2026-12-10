<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Models\CashDrawer;
use App\Models\Transaction;
use App\Services\CashDrawerReconciliation;
use App\Services\PaymentMethodRecap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileCashDrawerController extends Controller
{
    public function __construct(
        private PaymentMethodRecap $paymentRecap,
        private CashDrawerReconciliation $reconciliation,
    ) {}

    public function status(): JsonResponse
    {
        $drawer = CashDrawer::where('user_id', auth()->id())
            ->whereNull('closed_at')
            ->first();

        return response()->json([
            'is_open' => (bool) $drawer,
            'drawer_id' => $drawer?->id,
            'opened_at' => $drawer?->opened_at,
        ]);
    }

    public function open(Request $request): JsonResponse
    {
        $request->validate([
            'opening_amount' => 'required|numeric|min:0',
        ]);

        $user = auth()->user();

        $existingOpen = CashDrawer::where('user_id', $user->id)
            ->whereNull('closed_at')
            ->exists();

        if ($existingOpen) {
            return response()->json(['message' => 'Anda masih memiliki sesi kas yang terbuka.'], 422);
        }

        $drawer = CashDrawer::create([
            'tenant_id' => $user->tenant_id,
            'user_id' => $user->id,
            'opening_amount' => $request->opening_amount,
            'opened_at' => now(),
        ]);

        return response()->json([
            'message' => 'Kas berhasil dibuka.',
            'drawer_id' => $drawer->id,
            'opened_at' => $drawer->opened_at,
        ], 201);
    }

    /**
     * Tutup kas dari aplikasi mobile.
     *
     * `expected_amount` diambil dari `CashDrawerReconciliation`, sumber yang
     * sama dengan tutup kas web. Versi sebelumnya menghitung sendiri dengan
     * penyaring `tenant_id` + `created_at` — cacat #2 dan #3 `[BL-028]` yang
     * lolos dari Tahap A di jalur ini: dua kasir yang shift bersamaan sama-sama
     * mengaku memegang seluruh uang tunai toko, dan penjualan offline yang
     * tersinkron belakangan jatuh ke laci yang sedang terbuka saat sinkron.
     */
    public function close(Request $request): JsonResponse
    {
        $request->validate([
            'closing_amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        $drawer = CashDrawer::openFor(auth()->id());

        if (! $drawer) {
            return response()->json(['message' => 'Tidak ada sesi kas yang terbuka.'], 422);
        }

        $expectedAmount = $this->reconciliation->for($drawer)['expected_amount'];
        $closingAmount = $request->closing_amount;

        $drawer->update([
            'closing_amount' => $closingAmount,
            'expected_amount' => $expectedAmount,
            'difference' => $closingAmount - $expectedAmount,
            'notes' => $request->notes,
            'closed_at' => now(),
        ]);

        return response()->json([
            'message' => 'Kas berhasil ditutup.',
            'drawer_id' => $drawer->id,
            'expected_amount' => $expectedAmount,
            'closing_amount' => $closingAmount,
            'difference' => $drawer->difference,
        ]);
    }

    public function summary(CashDrawer $cashDrawer): JsonResponse
    {
        $user = auth()->user();

        if ($cashDrawer->tenant_id !== $user->tenant_id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        // Kasir hanya bisa lihat kas sendiri; owner bisa lihat semua
        if ($user->isCashier() && $cashDrawer->user_id !== $user->id) {
            return response()->json(['message' => 'Anda tidak memiliki akses ke sesi kas ini.'], 403);
        }

        // Himpunan transaksinya sama dengan yang dibaca `close()` lewat
        // `CashDrawerReconciliation`: penjualan yang tercatat masuk laci ini
        // (`cash_drawer_id`), bukan semua penjualan toko di rentang jam sesi.
        // Rekapnya tetap lewat `PaymentMethodRecap`, bukan `payment_summary`
        // milik rekonsiliasi — yang itu uang DISERAHKAN, belum dikurangi
        // kembalian, dan menampilkannya di sini membatalkan [BL-109].
        $drawerTransactions = $cashDrawer->transactions()
            ->where('status', Transaction::STATUS_COMPLETED)
            ->getQuery();

        $paymentSummary = $this->paymentRecap->for($drawerTransactions, $cashDrawer->tenant_id);

        return response()->json([
            'data' => [
                'drawer' => [
                    'id' => $cashDrawer->id,
                    'opening_amount' => $cashDrawer->opening_amount,
                    'closing_amount' => $cashDrawer->closing_amount,
                    'expected_amount' => $cashDrawer->expected_amount,
                    'difference' => $cashDrawer->difference,
                    'notes' => $cashDrawer->notes,
                    'opened_at' => $cashDrawer->opened_at,
                    'closed_at' => $cashDrawer->closed_at,
                    'is_open' => is_null($cashDrawer->closed_at),
                ],
                'transaction_count' => $this->reconciliation->for($cashDrawer)['transaction_count'],
                'payment_summary' => $paymentSummary,
            ],
        ]);
    }
}
