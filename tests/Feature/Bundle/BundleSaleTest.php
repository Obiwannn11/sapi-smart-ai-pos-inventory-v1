<?php

use App\Models\BundleRule;
use App\Models\DiscountRule;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\UpsellEvent;
use App\Models\User;
use App\Services\Bundle\BundleRuleWriter;
use App\Services\Bundle\OfflineBundleVerifier;
use App\Services\Reports\DiscountPerformance;
use App\Services\TransactionEditService;
use App\Services\TransactionService;
use App\Services\Upsell\UpsellIndexBuilder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

/**
 * Paket bundling berdiskon ([BL-103]): Nasi Goreng Rp 20.000 + Teh Manis
 * Rp 8.000, paket Rp 25.000 — jadi Teh terjual Rp 5.000 di dalam paket.
 * Modal Teh Rp 3.000 dan lantai 10% membuat batas untungnya Rp 3.500.
 */
beforeEach(function () {
    $this->tenant = Tenant::factory()->active()->create(['min_margin_percent' => 10]);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'owner']);
    $this->cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'cashier']);
    $this->cash = PaymentMethod::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'cash']);
    $this->rice = bundleVariant($this->tenant, 'Nasi Goreng', 20000, 9000);
    $this->tea = bundleVariant($this->tenant, 'Teh Manis', 8000, 3000);

    actingAs($this->owner);
});

function bundleVariant(Tenant $tenant, string $name, int $price, ?int $cost, int $stock = 50): ProductVariant
{
    return ProductVariant::factory()->create([
        'product_id' => Product::factory()->create(['tenant_id' => $tenant->id, 'name' => $name])->id,
        'name' => 'Reguler',
        'price' => $price,
        'cost_price' => $cost,
        'stock' => $stock,
        'expiry_date' => null,
    ]);
}

/** @param  array<string, mixed>  $data */
function makeBundle(array $data = []): BundleRule
{
    return app(BundleRuleWriter::class)->save(new BundleRule, [
        'trigger_variant_id' => test()->rice->id,
        'partner_variant_id' => test()->tea->id,
        'bundle_price' => 25000,
        'note' => 'Paket makan siang',
        ...$data,
    ], test()->owner);
}

/**
 * @param  list<array{0: ProductVariant, 1: int, 2?: array<string, mixed>}>  $lines
 * @return list<array<string, mixed>>
 */
function bundleItems(array $lines): array
{
    return array_map(fn (array $line) => [
        'variant_id' => $line[0]->id,
        'variant_name' => $line[0]->product->name,
        'qty' => $line[1],
        'unit_price' => (float) $line[0]->price,
        'modifiers' => [],
        ...($line[2] ?? []),
    ], $lines);
}

function sellBundle(array $lines, float $paid = 500000): Transaction
{
    return app(TransactionService::class)->checkout([
        'items' => bundleItems($lines),
        'payments' => [['payment_method_id' => test()->cash->id, 'amount' => $paid]],
    ]);
}

/** Satu penjualan offline Nasi + Teh sebagaimana dikirim POS. */
function syncBundle(array $lines, array $overrides = []): Transaction
{
    $items = bundleItems($lines);

    return app(TransactionService::class)->commitOffline([
        'client_uuid' => (string) Str::uuid(),
        'occurred_at' => now()->subHour()->toIso8601String(),
        'items' => $items,
        'payments' => [['payment_method_id' => test()->cash->id, 'amount' => 500000]],
        ...$overrides,
    ], test()->cashier);
}

/** @return array<string, mixed> */
function bundleClaim(BundleRule $rule, float $price = 5000): array
{
    return [
        'unit_price' => $price,
        'catalog_unit_price' => 8000,
        'bundle_rule_id' => $rule->id,
        'bundle_version_id' => $rule->currentVersion()->first()?->id,
    ];
}

function reviewCodes(Transaction $transaction): array
{
    return array_column($transaction->fresh()->sync_review_reasons ?? [], 'code');
}

// --- Kasir ---

test('paket berlaku dari isi keranjang dan menempel di baris pasangannya', function () {
    $rule = makeBundle();

    $sale = sellBundle([[$this->rice, 1], [$this->tea, 3]]);
    [$rice, $bundled, $rest] = $sale->items()->orderBy('id')->get()->all();

    expect((float) $sale->fresh()->total_amount)->toBe(41000.0)
        ->and((float) $rice->unit_price)->toBe(20000.0)
        ->and($rice->bundle_rule_id)->toBeNull()
        ->and($bundled->qty)->toBe(1)
        ->and((float) $bundled->unit_price)->toBe(5000.0)
        ->and((float) $bundled->discount_amount)->toBe(3000.0)
        ->and($bundled->discount_source)->toBe(TransactionItem::DISCOUNT_SOURCE_BUNDLE)
        ->and($bundled->bundle_rule_id)->toBe($rule->id)
        ->and($bundled->bundle_trigger_item_id)->toBe($rice->id)
        ->and($bundled->bundle_label)->toBe('Paket Nasi Goreng + Teh Manis')
        ->and($bundled->below_floor_approved_by)->toBeNull()
        ->and($rest->qty)->toBe(2)
        ->and((float) $rest->unit_price)->toBe(8000.0)
        ->and($this->tea->fresh()->stock)->toBe(47)
        ->and((float) $this->tea->fresh()->price)->toBe(8000.0);
});

test('paket yang dibayar pas tidak ditolak sebagai kurang bayar', function () {
    makeBundle();

    $payload = fn (int $amount) => [
        'items' => bundleItems([[$this->rice, 1], [$this->tea, 1]]),
        'payments' => [['payment_method_id' => $this->cash->id, 'amount' => $amount]],
    ];

    post('/cashier/transactions', $payload(24000))->assertSessionHasErrors();
    post('/cashier/transactions', $payload(25000))->assertSessionHasNoErrors();

    expect(Transaction::sole()->change_amount)->toEqual(0);
});

test('diskon barangnya sendiri menang bila sama besar atau lebih besar', function () {
    makeBundle();
    $discount = DiscountRule::factory()->create([
        'tenant_id' => $this->tenant->id,
        'product_variant_id' => $this->tea->id,
        'trigger' => 'manual',
        'percent' => 40,
    ]);

    $tea = sellBundle([[$this->rice, 1], [$this->tea, 1]])->items()->where('product_variant_id', $this->tea->id)->sole();

    expect($tea->discount_rule_id)->toBe($discount->id)
        ->and($tea->bundle_rule_id)->toBeNull()
        ->and((float) $tea->unit_price)->toBe(5000.0);
});

test('paket yang dihentikan, belum mulai, atau sudah berakhir tidak memotong apa pun', function (array $state) {
    makeBundle($state);

    expect((float) sellBundle([[$this->rice, 1], [$this->tea, 1]])->total_amount)->toBe(28000.0);
})->with([
    'dihentikan' => [['is_active' => false]],
    'belum mulai' => [['starts_on' => '2099-01-01']],
    'sudah berakhir' => [['ends_on' => '2020-01-01']],
]);

test('batas untung yang naik melewati persetujuan menjepit paket sampai disetujui ulang', function () {
    // Teh Rp 2.000, di bawah batas Rp 3.500, dan owner menyetujuinya.
    $rule = makeBundle(['bundle_price' => 22000]);

    $approved = sellBundle([[$this->rice, 1], [$this->tea, 1]])->items()->whereNotNull('bundle_rule_id')->sole();
    expect((float) $approved->unit_price)->toBe(2000.0)
        ->and($approved->below_floor_approved_by)->toBe($this->owner->id)
        ->and((float) $approved->margin_floor_at_sale)->toBe(3500.0);

    $this->tea->update(['cost_price' => 5000]);

    $clamped = sellBundle([[$this->rice, 1], [$this->tea, 1]])->items()->whereNotNull('bundle_rule_id')->sole();
    expect((float) $clamped->unit_price)->toBe(5500.0)
        ->and($clamped->below_floor_approved_by)->toBeNull();

    post("/owner/bundle-rules/{$rule->id}/reconfirm")->assertSessionHas('success');

    $again = sellBundle([[$this->rice, 1], [$this->tea, 1]])->items()->whereNotNull('bundle_rule_id')->sole();
    expect((float) $again->unit_price)->toBe(2000.0)
        ->and((float) $again->margin_floor_at_sale)->toBe(5500.0);
});

test('paket toko lain tidak pernah berlaku', function () {
    BundleRule::factory()->create([
        'trigger_variant_id' => $this->rice->id,
        'partner_variant_id' => $this->tea->id,
        'bundle_price' => 22000,
        'partner_price_at_approval' => 2000,
        'below_floor_approved_at' => now(),
        'floor_at_approval' => 9000,
    ]);

    expect((float) sellBundle([[$this->rice, 1], [$this->tea, 1]])->total_amount)->toBe(28000.0);
});

// --- Edit transaksi ---

function editBundleSale(Transaction $sale, array $lines): Transaction
{
    return app(TransactionEditService::class)->edit($sale->fresh(), [
        'items' => array_map(fn (array $line) => ['variant_id' => $line[0]->id, 'qty' => $line[1]], $lines),
        'payments' => [['payment_method_id' => test()->cash->id, 'amount' => 500000]],
    ], test()->owner)->fresh('items');
}

test('menghapus barang pemicu saat edit menggugurkan potongan paketnya', function () {
    makeBundle();
    $sale = sellBundle([[$this->rice, 1], [$this->tea, 1]]);

    $edited = editBundleSale($sale, [[$this->tea, 1]]);

    expect((float) $edited->total_amount)->toBe(8000.0)
        ->and($edited->items->sole()->bundle_rule_id)->toBeNull()
        ->and((float) $edited->items->sole()->discount_amount)->toBe(0.0);
});

test('edit memakai paket yang dibekukan penjualannya, bukan paket hari ini', function () {
    $rule = makeBundle();
    $sale = sellBundle([[$this->rice, 1], [$this->tea, 1]]);

    app(BundleRuleWriter::class)->save($rule, ['bundle_price' => 27000], $this->owner);

    // Dua pasang: keduanya memakai harga paket saat penjualannya terjadi.
    $edited = editBundleSale($sale, [[$this->rice, 2], [$this->tea, 3]]);
    $bundled = $edited->items->whereNotNull('bundle_rule_id')->sole();

    expect((float) $edited->total_amount)->toBe(58000.0)
        ->and($bundled->qty)->toBe(2)
        ->and((float) $bundled->unit_price)->toBe(5000.0)
        ->and($bundled->bundle_label)->toBe('Paket Nasi Goreng + Teh Manis')
        ->and($bundled->bundle_trigger_item_id)->toBe($edited->items->firstWhere('product_variant_id', $this->rice->id)->id);
});

test('edit tidak menambahkan paket yang tidak ada di penjualannya', function () {
    $sale = sellBundle([[$this->rice, 1]]);
    makeBundle();

    expect((float) editBundleSale($sale, [[$this->rice, 1], [$this->tea, 1]])->total_amount)->toBe(28000.0);
});

// --- Offline ---

test('penjualan paket offline yang cocok tersimpan tanpa penanda', function () {
    $rule = makeBundle();
    $this->travel(2)->hours();

    $sale = syncBundle([[$this->rice, 1], [$this->tea, 1, bundleClaim($rule)]]);
    $tea = $sale->items->firstWhere('product_variant_id', $this->tea->id);

    expect($sale->needsReview())->toBeFalse()
        ->and($tea->bundle_rule_id)->toBe($rule->id)
        ->and((float) $tea->unit_price)->toBe(5000.0)
        ->and($tea->bundle_label)->toBe('Paket Nasi Goreng + Teh Manis')
        ->and($tea->bundle_trigger_item_id)->toBe($sale->items->firstWhere('product_variant_id', $this->rice->id)->id);
});

test('paket yang diubah sesudah penjualan offline dinilai dengan versi saat itu', function () {
    $rule = makeBundle();
    $claim = bundleClaim($rule);
    $this->travel(3)->hours();
    $soldAt = now()->subHour()->toIso8601String();

    app(BundleRuleWriter::class)->save($rule, ['bundle_price' => 27000], $this->owner);
    $sale = syncBundle([[$this->rice, 1], [$this->tea, 1, $claim]], ['occurred_at' => $soldAt]);

    expect($sale->needsReview())->toBeFalse();

    // Terjual SESUDAH harganya diganti: perangkatnya memakai paket lama.
    $this->travel(3)->hours();
    $late = syncBundle([[$this->rice, 1], [$this->tea, 1, $claim]]);

    expect($late->needsReview())->toBeTrue()
        ->and(reviewCodes($late))->toBe([OfflineBundleVerifier::VERSION_CHANGED])
        ->and((float) $late->items->firstWhere('product_variant_id', $this->tea->id)->unit_price)->toBe(5000.0);
});

test('klaim paket offline yang tidak bisa dijelaskan ditandai dengan alasannya', function () {
    $rule = makeBundle();
    $this->travel(2)->hours();

    $noTrigger = syncBundle([[$this->tea, 1, bundleClaim($rule)]]);
    $wrongPrice = syncBundle([[$this->rice, 1], [$this->tea, 1, bundleClaim($rule, 4000)]]);
    $unknown = syncBundle([[$this->rice, 1], [$this->tea, 1, ['bundle_rule_id' => 999999] + bundleClaim($rule)]]);

    expect(reviewCodes($noTrigger))->toBe([OfflineBundleVerifier::MISSING_TRIGGER])
        ->and(reviewCodes($wrongPrice))->toBe([OfflineBundleVerifier::PRICE_MISMATCH])
        ->and(reviewCodes($unknown))->toBe([OfflineBundleVerifier::VERSION_UNKNOWN])
        ->and($unknown->items->firstWhere('product_variant_id', $this->tea->id)->bundle_rule_id)->toBeNull()
        // Harga yang sudah dibayar tidak pernah diubah (P6).
        ->and((float) $wrongPrice->items->firstWhere('product_variant_id', $this->tea->id)->unit_price)->toBe(4000.0);

    get('/owner/offline-review')->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps(fn (Assert $reload) => $reload
            ->where('transactions.data', fn ($rows) => collect($rows)
                ->pluck('review_reasons')->flatten()
                ->contains('Teh Manis: potongan paket tanpa barang pemicu yang cukup di transaksi ini.'))));
});

test('batas untung yang naik sebelum tersambung ditandai dan masuk hitungan di bawah batas', function () {
    $rule = makeBundle();
    $claim = bundleClaim($rule);
    $this->travel(2)->hours();
    $this->tea->update(['cost_price' => 6000]);

    $sale = syncBundle([[$this->rice, 1], [$this->tea, 1, $claim]]);
    $tea = $sale->items->firstWhere('product_variant_id', $this->tea->id);

    expect(reviewCodes($sale))->toBe([OfflineBundleVerifier::FLOOR_CHANGED])
        ->and((float) $tea->margin_floor_at_sale)->toBe(3500.0)
        ->and($tea->below_floor_approved_by)->toBe($this->owner->id);
});

test('paket offline yang kalah dari diskon barangnya sendiri ditandai', function () {
    $rule = makeBundle();
    DiscountRule::factory()->create([
        'tenant_id' => $this->tenant->id, 'product_variant_id' => $this->tea->id, 'trigger' => 'manual', 'percent' => 50,
    ]);
    $this->travel(2)->hours();

    expect(reviewCodes(syncBundle([[$this->rice, 1], [$this->tea, 1, bundleClaim($rule)]])))
        ->toBe([OfflineBundleVerifier::OWN_DISCOUNT_LARGER]);
});

test('kolom klaim paket selamat melewati validasi sinkronisasi', function () {
    $rule = makeBundle();
    $this->travel(2)->hours();
    actingAs($this->cashier);

    postJson('/cashier/transactions/sync', ['transactions' => [[
        'client_uuid' => (string) Str::uuid(),
        'occurred_at' => now()->subHour()->toIso8601String(),
        'total_amount' => 25000,
        'items' => bundleItems([[$this->rice, 1], [$this->tea, 1, bundleClaim($rule)]]),
        'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 25000]],
    ]]])->assertOk()->assertJsonPath('results.0.needs_review', false);

    expect(TransactionItem::whereNotNull('bundle_rule_id')->count())->toBe(1);
});

// --- Kartu saran ---

test('satu kartu per barang pemicu memuat semua pilihan paketnya', function () {
    $juice = bundleVariant($this->tenant, 'Jus Jeruk', 12000, 4000);
    makeBundle();
    makeBundle(['partner_variant_id' => $juice->id, 'bundle_price' => 28000]);
    // Rice berdiskon 10%: totalnya harus total sebenarnya, bukan harga paket.
    DiscountRule::factory()->create([
        'tenant_id' => $this->tenant->id, 'product_variant_id' => $this->rice->id, 'trigger' => 'manual', 'percent' => 10,
    ]);

    $cards = collect(app(UpsellIndexBuilder::class)->build($this->tenant)['by_variant'][$this->rice->id])
        ->where('type', UpsellEvent::TYPE_BUNDLE);

    expect($cards)->toHaveCount(1)
        ->and($cards->first()['label'])->toBe('Paket Nasi Goreng')
        ->and(array_column($cards->first()['options'], 'variant_id'))->toBe([$juice->id, $this->tea->id])
        ->and($cards->first()['options'][1])->toMatchArray(['price' => 5000.0, 'own_price' => 8000.0, 'saving' => 3000.0, 'total' => 23000.0]);
});

test('kartu paket tidak muncul saat stok pasangannya habis, saklarnya mati, atau di self-order', function () {
    makeBundle();
    $builder = app(UpsellIndexBuilder::class);
    $types = fn () => collect($builder->build($this->tenant->fresh())['by_variant'])->flatten(1)->pluck('type');

    expect($types())->toContain('bundle')
        ->and(collect($builder->forCart($this->tenant, [$this->rice->id]))->pluck('type'))->not->toContain('bundle');

    $this->tenant->update(['upsell_bundle_enabled' => false]);
    expect($types())->not->toContain('bundle')
        // Saklarnya hanya mematikan kartu; potongannya tetap berlaku.
        ->and((float) sellBundle([[$this->rice, 1], [$this->tea, 1]])->total_amount)->toBe(25000.0);

    $this->tenant->update(['upsell_bundle_enabled' => true]);
    $this->tea->update(['stock' => 0]);
    expect($types())->not->toContain('bundle');
});

test('layar kasir menerima paket beserta batas waktunya, tanpa batas untung', function () {
    $rule = makeBundle();

    get('/cashier/pos')->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps(fn (Assert $reload) => $reload
            ->where('bundles.offers.0.rule_id', $rule->id)
            ->where('bundles.offers.0.version_id', $rule->currentVersion()->first()->id)
            ->where('bundles.valid_until', now()->endOfDay()->toIso8601String())
            ->missing('bundles.offers.0.floor')));
});

// --- Laporan ---

test('laporan memisahkan potongan paket dari diskon per barang', function () {
    $rule = makeBundle();
    DiscountRule::factory()->create([
        'tenant_id' => $this->tenant->id, 'product_variant_id' => $this->rice->id, 'trigger' => 'manual', 'percent' => 10,
    ]);
    sellBundle([[$this->rice, 1], [$this->tea, 1]]);
    app(BundleRuleWriter::class)->delete($rule);

    $row = collect(app(DiscountPerformance::class)->for(TransactionItem::query()))->firstWhere('kind', DiscountPerformance::KIND_BUNDLE);

    expect($row)->toMatchArray([
        'label' => 'Paket Nasi Goreng + Teh Manis', 'status' => 'Sudah dihapus', 'total_given' => 3000.0,
    ]);

    get('/owner/reports/daily')->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps(fn (Assert $reload) => $reload
            ->where('discountSummary.total_given', fn ($value) => (float) $value === 5000.0)
            ->where('discountSummary.bundle_given', fn ($value) => (float) $value === 3000.0)));

    $csv = get('/owner/reports/monthly/export')->assertOk()->streamedContent();
    expect($csv)->toContain('"Potongan dari paket",3000')->toContain('"Potongan per barang",2000');

    $path = tempnam(sys_get_temp_dir(), 'paket').'.xlsx';
    file_put_contents($path, get('/owner/reports/monthly/export/excel')->assertOk()->streamedContent());
    $cells = collect(IOFactory::load($path)->getAllSheets())
        ->flatMap(fn ($sheet) => $sheet->toArray(null, false, false))
        ->mapWithKeys(fn (array $row) => [(string) $row[0] => $row[1] ?? null]);
    unlink($path);

    expect((float) $cells['Potongan dari paket'])->toBe(3000.0)
        ->and((float) $cells['Potongan per barang'])->toBe(2000.0);
});

test('kartu paket punya kolomnya sendiri di laporan saran jual', function () {
    $rule = makeBundle();

    app(TransactionService::class)->checkout([
        'items' => bundleItems([[$this->rice, 1], [$this->tea, 1]]),
        'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 25000]],
        'upsell_events' => [[
            'type' => UpsellEvent::TYPE_BUNDLE,
            'status' => UpsellEvent::STATUS_ACCEPTED,
            'reason' => UpsellEvent::REASON_BUNDLE_RULE,
            'label' => 'Paket Nasi Goreng + Teh Manis',
            'suggested_variant_id' => $this->tea->id,
            'trigger_variant_id' => $this->rice->id,
            'extra_amount' => 5000,
        ]],
    ]);

    get('/owner/reports/upsell')->assertInertia(fn (Assert $page) => $page
        ->where('sources.bundle.accepted', 1)
        ->where('sources.auto.shown', 0)
        ->where('sources.manual.shown', 0));
});

// --- Halaman owner ---

/** @return array<string, mixed> */
function bundleForm(array $overrides = []): array
{
    return [
        'trigger_variant_id' => test()->rice->id,
        'partner_variant_id' => test()->tea->id,
        'bundle_price' => 25000,
        'note' => 'Paket makan siang',
        ...$overrides,
    ];
}

test('owner menyimpan paket dan tiap perubahannya meninggalkan versi', function () {
    post('/owner/bundle-rules', bundleForm())->assertSessionHasNoErrors();
    $rule = BundleRule::sole();

    $this->put("/owner/bundle-rules/{$rule->id}", bundleForm(['bundle_price' => 26000]))->assertSessionHasNoErrors();
    post("/owner/bundle-rules/{$rule->id}/toggle");

    expect($rule->versions()->orderBy('id')->pluck('bundle_price')->map(fn ($price) => (float) $price)->all())
        ->toBe([25000.0, 26000.0, 26000.0])
        ->and($rule->versions()->whereNull('effective_until')->count())->toBe(1)
        ->and($rule->fresh()->is_active)->toBeFalse();

    $this->delete("/owner/bundle-rules/{$rule->id}");
    expect(BundleRule::count())->toBe(0)
        ->and($rule->versions()->whereNull('effective_until')->count())->toBe(0);
});

test('formulir menolak paket yang mustahil atau tidak menghemat', function (array $data, string $field) {
    post('/owner/bundle-rules', bundleForm($data))->assertSessionHasErrors($field);

    expect(BundleRule::count())->toBe(0);
})->with([
    'potongan melebihi harga pasangan' => [['bundle_price' => 19000], 'bundle_price'],
    'tidak menghemat' => [['bundle_price' => 28000], 'bundle_price'],
    'tanpa catatan' => [['note' => ''], 'note'],
    'di bawah batas untung tanpa persetujuan' => [['bundle_price' => 22000], 'confirm_below_floor'],
]);

test('paket di bawah batas untung tersimpan dengan siapa dan kapan menyetujuinya', function () {
    post('/owner/bundle-rules', bundleForm(['bundle_price' => 22000]))
        ->assertSessionHasErrors(['confirm_below_floor' => 'Barang pasangan terjual Rp 2.000, di bawah batas untung Rp 3.500 (selisih Rp 1.500). Centang untuk menyetujuinya.']);

    post('/owner/bundle-rules', bundleForm(['bundle_price' => 22000, 'confirm_below_floor' => true]))->assertSessionHasNoErrors();

    expect(BundleRule::sole()->below_floor_approved_by)->toBe($this->owner->id)
        ->and(BundleRule::sole()->below_floor_approved_at)->not->toBeNull();

    $this->tea->update(['cost_price' => 5000]);

    get('/owner/bundle-rules')->assertInertia(fn (Assert $page) => $page
        ->component('Owner/BundleRules/Index')
        ->loadDeferredProps(fn (Assert $reload) => $reload->where('rules.0.effective.needs_reconfirm', true)));
});

test('paket hanya bisa ditulis pemilik, untuk barang tokonya sendiri', function () {
    $foreign = bundleVariant(Tenant::factory()->active()->create(), 'Es Batu', 5000, 1000);
    post('/owner/bundle-rules', bundleForm(['partner_variant_id' => $foreign->id]))->assertSessionHasErrors('partner_variant_id');

    $theirs = BundleRule::factory()->create();
    post("/owner/bundle-rules/{$theirs->id}/toggle")->assertNotFound();

    actingAs($this->cashier);
    post('/owner/bundle-rules', bundleForm());

    expect(BundleRule::withoutGlobalScopes()->count())->toBe(1);
});
