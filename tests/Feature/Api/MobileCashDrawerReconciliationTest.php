<?php

use App\Models\CashDrawer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashDrawerReconciliation;
use App\Services\TransactionService;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\actingAs;

/**
 * Tutup kas dan rekap sesi di API mobile membaca angka yang sama dengan kasir
 * web ([BL-028]).
 *
 * `close()` mobile dulu menghitung sendiri dengan penyaring `tenant_id` +
 * `created_at` — cacat #2 dan #3 yang sudah diperbaiki Tahap A untuk web.
 * Penjualannya di sini dicatat lewat `TransactionService`, jalur yang benar
 * mengisi `cash_drawer_id`, supaya yang diuji adalah perjalanan uangnya dan
 * bukan baris yang disusun tangan.
 */
beforeEach(function () {
    $this->tenant = Tenant::factory()->create();

    $this->cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'role' => 'cashier',
    ]);

    $this->otherCashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'role' => 'cashier',
    ]);

    $product = Product::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->variant = ProductVariant::factory()->create([
        'product_id' => $product->id, 'price' => 25_000, 'stock' => 500,
    ]);

    $this->cash = PaymentMethod::factory()->create(['tenant_id' => $this->tenant->id]);
});

function mobileReconciliationDrawer(User $user, int $opening, mixed $openedAt, mixed $closedAt = null): CashDrawer
{
    return CashDrawer::factory()->create([
        'tenant_id' => $user->tenant_id,
        'user_id' => $user->id,
        'opening_amount' => $opening,
        'opened_at' => $openedAt,
        'closed_at' => $closedAt,
    ]);
}

/** Penjualan tunai online lewat checkout(), dengan kembalian. */
function mobileReconciliationSale(User $user): Transaction
{
    actingAs($user);

    return app(TransactionService::class)->checkout([
        'items' => [[
            'variant_id' => test()->variant->id,
            'variant_name' => 'Variant',
            'qty' => 2,
            'unit_price' => 25_000,
            'modifiers' => [],
        ]],
        'payments' => [[
            'payment_method_id' => test()->cash->id,
            'amount' => 100_000,
        ]],
    ])->fresh();
}

/** Penjualan offline yang TERJADI pada $occurredAt, tersinkron sekarang. */
function mobileReconciliationOfflineSale(User $user, string $occurredAt): Transaction
{
    return app(TransactionService::class)->commitOffline([
        'client_uuid' => (string) Str::uuid(),
        'occurred_at' => $occurredAt,
        'device_id' => 'till-01',
        'items' => [[
            'variant_id' => test()->variant->id,
            'variant_name' => 'Variant',
            'qty' => 4,
            'unit_price' => 25_000,
            'modifiers' => [],
            'notes' => null,
        ]],
        'payments' => [[
            'payment_method_id' => test()->cash->id,
            'amount' => 100_000,
        ]],
    ], $user)->fresh();
}

test('closing on mobile counts only the cashier\'s own drawer when shifts overlap', function () {
    $drawer = mobileReconciliationDrawer($this->cashier, 500_000, now()->subHours(4));
    $otherDrawer = mobileReconciliationDrawer($this->otherCashier, 300_000, now()->subHours(3));

    $sale = mobileReconciliationSale($this->cashier);
    $otherSale = mobileReconciliationSale($this->otherCashier);

    $expected = 500_000 + (float) $sale->total_amount;

    Sanctum::actingAs($this->cashier, ['mobile:use']);

    // Versi lama menyaring tenant_id saja: laci ini ikut mengaku memegang
    // penjualan kasir lain.
    $this->postJson('/api/v1/mobile/cash-drawer/close', ['closing_amount' => $expected])
        ->assertOk()
        ->assertJsonPath('drawer_id', $drawer->id);

    expect((float) $drawer->fresh()->expected_amount)->toBe($expected)
        ->and((float) $drawer->fresh()->difference)->toBe(0.0)
        ->and($otherDrawer->fresh()->isOpen())->toBeTrue();

    Sanctum::actingAs($this->otherCashier, ['mobile:use']);

    $this->postJson('/api/v1/mobile/cash-drawer/close', ['closing_amount' => 0])
        ->assertOk()
        ->assertJsonPath('drawer_id', $otherDrawer->id);

    expect((float) $otherDrawer->fresh()->expected_amount)->toBe(300_000 + (float) $otherSale->total_amount);
});

test('an offline sale that happened before the session is not counted when closing on mobile', function () {
    $yesterday = mobileReconciliationDrawer(
        $this->cashier, 200_000, now()->subDay()->subHours(4), now()->subDay()->addHours(4),
    );
    $drawer = mobileReconciliationDrawer($this->cashier, 500_000, now()->subHours(4));

    // Terjadi kemarin, tersinkron sekarang: created_at-nya jatuh di dalam sesi
    // yang sedang terbuka, tapi uangnya diterima laci kemarin.
    $offline = mobileReconciliationOfflineSale($this->cashier, now()->subDay()->toDateTimeString());
    $sale = mobileReconciliationSale($this->cashier);

    expect($offline->cash_drawer_id)->toBe($yesterday->id)
        ->and($offline->created_at->greaterThan($drawer->opened_at))->toBeTrue();

    $expected = 500_000 + (float) $sale->total_amount;

    Sanctum::actingAs($this->cashier, ['mobile:use']);

    $this->postJson('/api/v1/mobile/cash-drawer/close', ['closing_amount' => $expected])
        ->assertOk()
        ->assertJsonPath('drawer_id', $drawer->id);

    expect((float) $drawer->fresh()->expected_amount)->toBe($expected)
        ->and((float) $drawer->fresh()->difference)->toBe(0.0);
});

test('mobile close stores the same expected amount the web reconciliation reports', function () {
    $drawer = mobileReconciliationDrawer($this->cashier, 500_000, now()->subHours(4));
    mobileReconciliationDrawer($this->otherCashier, 300_000, now()->subHours(3));

    mobileReconciliationSale($this->cashier);
    mobileReconciliationSale($this->otherCashier);
    mobileReconciliationOfflineSale($this->cashier, now()->subDay()->toDateTimeString());

    $reconciled = app(CashDrawerReconciliation::class)->for($drawer)['expected_amount'];

    Sanctum::actingAs($this->cashier, ['mobile:use']);

    $this->postJson('/api/v1/mobile/cash-drawer/close', ['closing_amount' => 0])->assertOk();

    expect((float) $drawer->fresh()->expected_amount)->toBe($reconciled);
});

test('mobile summary recaps exactly the transactions the close counted', function () {
    $drawer = mobileReconciliationDrawer($this->cashier, 500_000, now()->subHours(4));
    mobileReconciliationDrawer($this->otherCashier, 300_000, now()->subHours(3));

    $sale = mobileReconciliationSale($this->cashier);
    mobileReconciliationSale($this->otherCashier);
    mobileReconciliationOfflineSale($this->cashier, now()->subDay()->toDateTimeString());

    Sanctum::actingAs($this->cashier, ['mobile:use']);

    $this->postJson('/api/v1/mobile/cash-drawer/close', ['closing_amount' => 0])->assertOk();

    // Rekapnya bersih dari kembalian ([BL-109]), jadi baris tunainya sama
    // dengan total penjualan — dan hanya penjualan yang masuk laci ini.
    $this->getJson("/api/v1/mobile/cash-drawer/{$drawer->id}/summary")
        ->assertOk()
        ->assertJsonPath('data.transaction_count', 1)
        ->assertJsonCount(1, 'data.payment_summary')
        ->assertJsonPath('data.payment_summary.0.total', (int) $sale->total_amount);
});

test('closing on mobile without an open session is rejected', function () {
    mobileReconciliationDrawer($this->otherCashier, 300_000, now()->subHours(3));

    Sanctum::actingAs($this->cashier, ['mobile:use']);

    $this->postJson('/api/v1/mobile/cash-drawer/close', ['closing_amount' => 0])
        ->assertStatus(422);
});
